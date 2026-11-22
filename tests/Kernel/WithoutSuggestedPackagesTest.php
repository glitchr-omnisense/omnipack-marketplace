<?php

namespace Tests\Base\Marketplace\Kernel;

use Base\Marketplace\EntitySubscriber\IssuedInvoices;
use Base\Marketplace\Invoice\FacturX;
use Base\Marketplace\Service\CompanyRegistry;
use Base\Marketplace\Service\Invoices;
use Base\Marketplace\Service\VatNumbers;
use Omnistate\Omnistate;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * omnipack/marketplace 3.0 presumes no provider: the registers' providers (omnistate/annuaire-entreprises,
 * omnistate/vies), the PDF and e-invoice engines (dompdf/dompdf, horstoeko/zugferd) and the persistence's bridge
 * (omnibridge/doctrine) are suggested, its family core (omnisense/omnistate) stays required. The bundle boots and
 * works without them: a company or a VAT number is "unavailable", an invoice is its page, its e-mail its link.
 */
final class WithoutSuggestedPackagesTest extends TestCase
{
    /** The suggested packages a host may leave out, and the namespaces they would bring. */
    private const SUGGESTED = [
        'dompdf/dompdf' => 'Dompdf\\',
        'horstoeko/zugferd' => 'horstoeko\\zugferd\\',
        'omnistate/annuaire-entreprises' => 'Omnistate\\AnnuaireEntreprises\\',
        'omnistate/vies' => 'Omnistate\\Vies\\',
    ];

    private static function composer(): array
    {
        return json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/composer.json'), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testTheProvidersAndEnginesAreSuggestedNotRequired(): void
    {
        $composer = self::composer();
        foreach ([...array_keys(self::SUGGESTED), 'omnibridge/doctrine'] as $package) {
            self::assertArrayNotHasKey($package, $composer['require'], $package.' is not required');
            self::assertArrayHasKey($package, $composer['suggest'], $package.' is suggested');
            self::assertArrayHasKey($package, $composer['require-dev'], $package.' is there for the bundle\'s own suite');
        }
        self::assertArrayHasKey('omnisense/omnistate', $composer['require'], 'the registers\' family core stays');
    }

    /** The source names no Doctrine ORM, DBAL or omnibridge/doctrine class: the persistence is the host's choice. */
    public function testTheSourceNamesNoPersistence(): void
    {
        $named = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' === $file->getExtension() && preg_match_all('/^use (Doctrine\\\\(?:ORM|DBAL)\\\\|Omnibridge\\\\Doctrine\\\\)\S+;/m', (string) file_get_contents($file->getPathname()), $m)) {
                $named[] = $file->getFilename().': '.implode(', ', $m[0]);
            }
        }
        self::assertSame([], $named);
    }

    public function testTheFacturXProfileIsZugferdsEn16931(): void
    {
        if (!FacturX::available()) {
            self::markTestSkipped('horstoeko/zugferd (suggested) is not installed.');
        }
        self::assertSame(\horstoeko\zugferd\ZugferdProfiles::PROFILE_EN16931, FacturX::PROFILE);
    }

    public function testWithoutARegistryTheNumbersAreUnavailable(): void
    {
        $omnistate = new Omnistate();
        self::assertSame(CompanyRegistry::UNAVAILABLE, (new CompanyRegistry($omnistate))->lookup('552 100 554 00054')['status'], 'no company registry installed');
        self::assertSame(CompanyRegistry::INVALID, (new CompanyRegistry($omnistate))->lookup('123')['status'], 'checked here first, without a registry');
        self::assertSame(VatNumbers::UNAVAILABLE, (new VatNumbers($omnistate))->check('DE123456789')['status'], 'no VAT registry installed');
        self::assertSame(VatNumbers::NOT_A_NUMBER, (new VatNumbers($omnistate))->check('nope')['status']);
    }

    /**
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheBundleBootsWithItsCoreOnly(): void
    {
        if (!class_exists('App\\Kernel')) {
            self::markTestSkipped('Needs a host application (its kernel).');
        }
        WithoutSuggestedPackagesKernel::hide(array_values(self::SUGGESTED));
        $kernel = new WithoutSuggestedPackagesKernel('test', true);
        ob_start(); // omnibase's cache warmers say what they warm
        try {
            $kernel->boot();
        } finally {
            ob_end_clean();
        }
        try {
            $container = $kernel->getContainer();
            if (!$container->hasParameter('marketplace.invoice.prefix')) {
                self::markTestSkipped('The host application does not load omnipack/marketplace.');
            }
            self::assertFalse(class_exists(\Dompdf\Dompdf::class), 'hidden');
            self::assertFalse(Invoices::hasPdf(), 'no PDF engine: an invoice is its page');
            self::assertFalse(FacturX::available(), 'no Factur-X');
            self::assertInstanceOf(Invoices::class, $container->get('test.service_container')->get(Invoices::class), 'the invoices\' service is made without zugferd');
            self::assertNotNull($container->get('router')->getRouteCollection()->get('marketplace_invoice'), 'the invoices\' page is routed');

            $services = $container->get('test.service_container');
            self::assertTrue($services->has(IssuedInvoices::class), 'the issued invoices\' guard listens on every persistence');
            if ($services->has(VatNumbers::class)) {
                self::assertSame(VatNumbers::UNAVAILABLE, $services->get(VatNumbers::class)->check('DE123456789')['status'], 'without omnistate/vies');
            }
            if ($services->has(CompanyRegistry::class)) {
                self::assertSame(CompanyRegistry::UNAVAILABLE, $services->get(CompanyRegistry::class)->lookup('55210055400054')['status'], 'without omnistate/annuaire-entreprises');
            }
            try {
                (new FacturX())->xml((new \ReflectionClass(\Base\Marketplace\Entity\Invoice::class))->newInstanceWithoutConstructor());
                self::fail('The Factur-X needs horstoeko/zugferd.');
            } catch (\LogicException $e) {
                self::assertStringContainsString('composer require horstoeko/zugferd', $e->getMessage());
            }
        } finally {
            $kernel->shutdown();
            (new \Symfony\Component\Filesystem\Filesystem())->remove($kernel->getCacheDir());
        }
    }
}
