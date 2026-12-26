<?php

namespace Tests\Base\Marketplace\Http;

use Base\Admin\Context\MomentZone;
use Base\Marketplace\Controller\Admin\QuotePipelineController;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Address\ShippingAddress;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Request;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\Service\TransmissionSchemaTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * The hours this bundle prints itself in the back office are in the zone omnipack/admin shows the others in
 * (Base\Admin\Context\MomentZone): 23:30 UTC in January is half past midnight, the day after, for a shop in Paris.
 * What is stored does not move, and a calendar day stays one.
 */
final class BackOfficeHoursTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;
    use TransmissionSchemaTrait;

    private const LATE = '2026-01-15 23:30:00';

    private string $iniZone;
    private string $phpZone;

    protected function setUp(): void
    {
        if (!class_exists(MomentZone::class)) {
            self::markTestSkipped('This omnipack/admin shows its hours in PHP\'s zone, and so does the bundle.');
        }
        $this->iniZone = (string) \ini_get('date.timezone');
        $this->phpZone = date_default_timezone_get();
        parent::setUp();
        $this->createTransmissionSchema();
        $this->signInToTheBackOffice();
        $this->zones('Europe/Paris', 'UTC');
    }

    protected function tearDown(): void
    {
        if (isset($this->phpZone)) {
            $this->zones($this->iniZone, $this->phpZone);
        }
        parent::tearDown();
    }

    /** The application's zone, and the visitor's: UTC when it is not known. */
    private function zones(string $application, string $visitor): void
    {
        ini_set('date.timezone', $application);
        date_default_timezone_set($visitor);
    }

    /** Half past eleven at night, UTC, in those columns of its row. */
    private function write(object $record, string ...$properties): void
    {
        $shape = $this->entityManager->getClassMetadata($record::class);
        foreach ($properties as $property) {
            self::assertSame(1, (int) $this->entityManager->getConnection()->executeStatement(sprintf('UPDATE %s SET %s = ? WHERE id = ?', $shape->getTableName(), $shape->getColumnName($property)), [self::LATE, $record->getId()]));
        }
        $this->entityManager->clear();
    }

    private function page(string $path): string
    {
        $response = $this->open($path);
        self::assertSame(200, $response->getStatusCode(), $this->said($response));

        return $this->text($response);
    }

    /** What the row keeps, as it is written. */
    private function stored(object $record, string $property): string
    {
        $shape = $this->entityManager->getClassMetadata($record::class);

        return substr((string) $this->entityManager->getConnection()->fetchOne(sprintf('SELECT %s FROM %s WHERE id = ?', $shape->getColumnName($property), $shape->getTableName()), [$record->getId()]), 0, 19);
    }

    private function paid(): Order
    {
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $order->setShippingAddress((new ShippingAddress('Camille Durand'))->setStreetAddress('3 quai Haut')->setZipCode('67000')->setCity('Strasbourg')->setCountry('FR'));
        $this->entityManager->flush();
        $payment = $order->getTransactions()->first();
        $this->write($payment, 'createdAt');
        $this->write($order, 'paidAt', 'updatedAt');

        return $order;
    }

    public function testAQuotes(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000))->setValidUntil(new \DateTimeImmutable('2026-02-15'));
        $this->entityManager->flush();
        $this->write($quote, 'createdAt');

        self::assertMatchesRegularExpression('~'.$quote->getReference().'.{0,300}2026-01-16 00:30~', $this->page('/admin/quotes'));
        // The quotes by status, asked by their controller as in QuotePipelineTest: created that day, its last day is a day.
        $request = Request::create('/admin/quotes', 'GET', [], $this->cookies);
        $request->attributes->add(['_controller' => QuotePipelineController::class.'::index', '_route' => 'admin_crud_quotes_index', '_nest' => true]);
        self::assertStringContainsString('16/01/2026 → 15/02/2026', $this->text(self::$kernel->handle($request)));

        // The visitor's own zone, once known.
        $this->zones('Europe/Paris', 'America/New_York');
        $this->entityManager->clear();
        self::assertMatchesRegularExpression('~'.$quote->getReference().'.{0,300}2026-01-15 18:30~', $this->page('/admin/quotes'));
        self::assertSame(self::LATE, $this->stored($quote, 'createdAt'));
    }

    public function testAnOrdersPayments(): void
    {
        $order = $this->paid();

        foreach (['UTC' => '16/01/2026 00:30', 'America/New_York' => '15/01/2026 18:30'] as $visitor => $shown) {
            $this->zones('Europe/Paris', $visitor);
            $this->entityManager->clear();
            $page = $this->page('/admin/orders/'.$order->getId());
            self::assertSame(2, substr_count($page, $shown), 'its money, its payment: '.$page);
            // Its note is an ICU message, whose zone is PHP's when it was first used: one a process, one visitor's.
            'UTC' !== $visitor || self::assertStringContainsString('Last change Jan 16, 2026, 12:30', $page);
        }
        self::assertSame(self::LATE, $this->stored($order, 'paidAt'));
    }

    public function testTheListToShips(): void
    {
        $order = $this->paid();
        $this->signIn($this->user('staff')->setRoles(['ROLE_ADMIN']));

        self::assertMatchesRegularExpression('~'.$order->getReference().'.{0,200}16/01/2026 00:30~', $this->page('/admin/commandes/a-expedier'));
    }

    public function testAnInvoices(): void
    {
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $invoice = self::getContainer()->get(Invoices::class)->issue($order);
        // Issued, it does not change: written as a worker would have.
        $this->write($invoice, 'issuedAt', 'sentAt', 'paidAt', 'cancelledAt');

        self::assertMatchesRegularExpression('~'.$invoice->getNumber().'.{0,300}2026-01-16 00:30~', $this->page('/admin/invoices'));
        self::assertSame(4, substr_count($this->page('/admin/invoices/'.$invoice->getId()), '2026-01-16 00:30'));
        self::assertSame(self::LATE, $this->stored($invoice, 'issuedAt'));
    }
}
