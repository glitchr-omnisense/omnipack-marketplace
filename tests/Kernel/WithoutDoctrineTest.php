<?php

namespace Tests\Base\Marketplace\Kernel;

use Base\Admin\AdminBundle;
use Base\Database\Repository\Repositories;
use Base\Marketplace\Entity\Store;
use Base\Marketplace\MarketplaceBundle;
use Base\Testing\PackageKernel;
use Base\Testing\WithoutPackages;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * omnipack/marketplace 4.0 requires no Doctrine package: Doctrine's namespaces made absent from the process
 * (Base\Testing\WithoutPackages), the bundle on the core alone and omnibridge/eloquent on SQLite
 * (Base\Testing\PackageKernel). Its entities are discovered (src/Entity, and the invoices' transmissions where
 * omnisense/omnibill is there - tests/omnibill.php stands in for it), its enumerations are column types (src/Enum),
 * omnibridge:schema:create makes their tables, a store is written and read back through its repository. The seller
 * (MerchantInterface) is bound to the user by Fixtures\SellerTargetBundle: a Doctrine-free site has no setting for it yet.
 */
final class WithoutDoctrineTest extends TestCase
{
    /**
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheShopRunsWithoutDoctrine(): void
    {
        if (!class_exists(PackageKernel::class) || !class_exists('Omnibridge\\Eloquent\\Omnibase\\EloquentPersistence') || !\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs omnisense/omnibase 7.2, omnibridge/eloquent and pdo_sqlite.');
        }
        // Doctrine, and the suggested gateways and carriers, whose bundles a site registers with them.
        WithoutPackages::install([...WithoutPackages::DOCTRINE, 'Omnitrade\\', 'Omnibus\\']);
        self::assertFalse(class_exists(\Doctrine\ORM\EntityManager::class));

        $kernel = new PackageKernel([AdminBundle::class, \Omnistate\Bridge\Symfony\OmnistateBundle::class, MarketplaceBundle::class, Fixtures\SellerTargetBundle::class], [
            'framework' => ['http_client' => true], // the registers' providers ask Symfony's client
        ], name: 'marketplace-without-doctrine');
        $kernel->clean();
        ob_start(); // omnibase's cache warmers say what they warm
        try {
            $kernel->createSchema();
        } finally {
            ob_end_clean();
        }
        $container = $kernel->getContainer();
        self::assertSame('eloquent', $container->getParameter('base.persistence'));

        $pdo = $container->get('omnibridge.eloquent.connection')->getPdo();
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(\PDO::FETCH_COLUMN);
        // The invoices' flows only with omnisense/omnibill (MarketplaceExtension maps them with it).
        $expected = ['marketplaceStore', 'marketplaceOrder', 'marketplaceInvoice', 'marketplace_quote'];
        if (class_exists('Omnibill\\Registry')) {
            $expected[] = 'marketplace_invoice_flow';
        }
        foreach ($expected as $table) {
            self::assertContains($table, $tables, $table.' made by omnibridge:schema:create');
        }

        $unitOfWork = $container->get(\Base\Contract\UnitOfWork::class);
        $store = new Store();
        $store->setTitle('Without Doctrine');
        $unitOfWork->persist($store);
        $unitOfWork->flush();
        $unitOfWork->clear();
        $read = $container->get(Repositories::class)->of(Store::class)->find($store->getId());
        self::assertInstanceOf(Store::class, $read);
        self::assertSame('Without Doctrine', $read->getTitle());

        self::assertSame([], array_values(array_filter(get_declared_classes(), static fn (string $class): bool => str_starts_with($class, 'Doctrine\\ORM\\') || str_starts_with($class, 'Symfony\\Bridge\\Doctrine\\'))));
        $kernel->shutdown();
        $kernel->clean();
    }
}
