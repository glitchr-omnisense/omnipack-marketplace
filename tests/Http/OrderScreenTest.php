<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Event\OrderPaidEvent;
use Base\Marketplace\EventListener\InvoiceOnPaymentListener;
use Base\Marketplace\Service\Checkout;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Request;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\Service\TransmissionSchemaTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** An order as the shop reads it in the back office, and the invoice it issues from there. */
final class OrderScreenTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;
    use TransmissionSchemaTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTransmissionSchema();
        $this->signInToTheBackOffice();
    }

    /** Ordered with a transfer: placed, its money awaited. */
    private function awaited(): Order
    {
        $order = new Order($this->store());
        $order->setCustomer($this->user('buyer'));
        $order->setRegion($this->region);
        $item = new Order\OrderItem($this->goods('panneau', 30000), 2);
        $order->addItem($item);
        $this->entityManager->persist($order);
        $this->entityManager->persist($item);
        $this->entityManager->flush();
        self::assertTrue(self::getContainer()->get(Checkout::class)->settle($order, $this->payment('manual'))->isPending());
        self::assertTrue($order->isPaid(), 'placed');
        self::assertNull($order->getPaidAt(), 'its money has not come');

        return $order;
    }

    private function kept(Order $order): Order
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Order::class, $order->getId());
    }

    /** An action's button in the order's page, pressed: its form, posted as the page prints it. */
    private function press(Order $order, string $action): ?string
    {
        $page = $this->open('/admin/orders/'.$order->getId());
        self::assertSame(200, $page->getStatusCode(), $this->said($page));
        $path = '/admin/orders/'.$order->getId().'/'.$action;
        if (!preg_match('~<form[^>]*action="'.preg_quote($path, '~').'/?"[^>]*>.*?name="_token" value="([^"]+)".*?</form>~s', (string) $page->getContent(), $form)) {
            return null;
        }
        self::assertTrue($this->ask($path, ['_token' => $form[1]])->isRedirection());

        return $form[0];
    }

    public function testAnOrderWhoseMoneyHasNotComeIsInvoicedByChoiceOnly(): void
    {
        $order = $this->awaited();

        self::assertNull($this->press($order, 'invoice'), 'no button as if it were paid');
        $form = $this->press($order, 'invoice-before-payment');
        self::assertNotNull($form, 'its own button');
        self::assertStringContainsString('data-confirm=', $form, 'which asks first');

        $invoice = self::getContainer()->get(Invoices::class)->of($this->kept($order));
        self::assertNotNull($invoice);
        self::assertSame(60000, $invoice->getTotals()['due'], 'all of it is still to pay');
        self::assertSame(0, $invoice->getTotals()['paid']);
        self::assertFalse($invoice->isPaid());
        self::assertNull($this->press($order, 'invoice-before-payment'), 'once');

        // The transfer arrives.
        $order = $this->kept($order);
        self::getContainer()->get(Checkout::class)->confirm($order, $order->getTransactions()->first());
        self::assertTrue(self::getContainer()->get(Invoices::class)->of($order)->isPaid(), 'the invoice says so');
    }

    public function testTheInvoiceOfAPaidOrderIsRefusedWhileTheMoneyIsAwaited(): void
    {
        $order = $this->awaited();
        $token = $this->actionToken('issueInvoice');

        self::assertTrue($this->ask('/admin/orders/'.$order->getId().'/invoice', ['_token' => $token])->isRedirection());

        self::assertNull(self::getContainer()->get(Invoices::class)->of($this->kept($order)));
    }

    public function testNoInvoiceIssuesItselfBeforeTheMoneyComes(): void
    {
        $order = $this->awaited();
        $invoices = self::getContainer()->get(Invoices::class);

        (new InvoiceOnPaymentListener($invoices, true))(new OrderPaidEvent($order));

        self::assertNull($invoices->of($order));
    }

    public function testAPaidOrderHasItsInvoiceInOnePress(): void
    {
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);

        self::assertNull($this->press($order, 'invoice-before-payment'));
        self::assertNotNull($this->press($order, 'invoice'));
        self::assertNotNull(self::getContainer()->get(Invoices::class)->of($this->kept($order)));
    }
}
