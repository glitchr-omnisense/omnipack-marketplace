<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Invoice;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Address\BillingAddress;
use Base\Marketplace\Entity\Order\Method\ShippingMethod;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Event\OrderPaidEvent;
use Base\Marketplace\EventListener\InvoiceOnPaymentListener;
use Base\Marketplace\Invoice\UnissuedInvoices;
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

    /** Its page says what is ordered, by whom, to where, whether the money came, and leads to its invoice. */
    public function testAnOrderIsReadOnItsPage(): void
    {
        $this->signInToTheBackOffice('fr');
        $order = $this->awaited();
        $address = new BillingAddress('Camille Durand');
        $address->setStreetAddress('12 rue des Tanneurs')->setZipCode('67000')->setCity('Strasbourg')->setCountry('FR');
        $order->setBillingAddress($address);
        $order->getItems()->first()->setComment("À Lucie\net Paul");
        $this->entityManager->flush();

        $html = (string) $this->open('/admin/orders/'.$order->getId())->getContent();
        self::assertStringContainsString("<small>À Lucie\net Paul</small>", $html, 'the words to engrave, on the lines they were typed on');
        self::assertMatchesRegularExpression('/\.marketplace-lines small \{ white-space: pre-line; \}/', $html);
        $order->getItems()->first()->setComment(null);
        $this->entityManager->flush();

        $page = $this->text($this->open('/admin/orders/'.$order->getId()));
        self::assertStringContainsString('panneau 300,00 € 2 600,00 €', $page, 'its line: the price of one, how many, the amount');
        self::assertStringContainsString('Camille Durand 12 rue des Tanneurs 67000 Strasbourg France', $page);
        self::assertStringContainsString('En attente de paiement 600,00 €', $page, 'placed, and not paid');
        self::assertDoesNotMatchRegularExpression('/ORDER_|PAYMENT_|Last change|UTC/', $page);

        $order = $this->kept($order);
        self::getContainer()->get(Checkout::class)->confirm($order, $order->getTransactions()->first());
        $invoice = self::getContainer()->get(Invoices::class)->issue($order);
        $response = $this->open('/admin/orders/'.$order->getId());
        $page = $this->text($response);
        self::assertStringContainsString('Payée 600,00 €', $page);
        self::assertStringNotContainsString('En attente de paiement', $page);
        self::assertStringContainsString('href="/factures/'.$invoice->getNumber().'"', (string) $response->getContent(), 'its invoice is one click away');
        self::assertStringContainsString('Facture '.$invoice->getNumber(), $page);

        $list = $this->text($this->open('/admin/orders'));
        self::assertStringContainsString('600,00 €', $list, 'the list has its total');
        self::assertDoesNotMatchRegularExpression('/ORDER_|PAYMENT_/', $list);
    }

    public function testAQuoteIsReadOnItsPage(): void
    {
        $this->signInToTheBackOffice('fr');
        $quote = $this->sentQuote(new QuoteLine(null, 1, 120050, 1, 'Enseigne lumineuse'), new QuoteLine(null, 2, 35000, 1, 'Pose sur place'));

        $page = $this->text($this->open('/admin/quotes/'.$quote->getId()));

        self::assertStringContainsString('Enseigne lumineuse TVA 0 % 1 200,50 € 1 1 200,50 €', $page);
        self::assertStringContainsString('Pose sur place TVA 0 % 350,00 € 2 700,00 €', $page);
        self::assertStringContainsString('1 900,50 €', $page, 'its total');
    }

    /** The VAT its lines will bear is read before it is sent: a free line has its store's rate, which may have none. */
    public function testAQuoteSaysTheVatOfItsLines(): void
    {
        $this->signInToTheBackOffice('fr');
        $sign = $this->goods('enseigne', 10000);
        $this->vatAt(0.1, $sign);
        $quote = $this->sentQuote(new QuoteLine($sign, 1, 10000), new QuoteLine(null, 1, 5000, 1, 'Livraison'));
        $path = '/admin/quotes/'.$quote->getId();

        $page = $this->text($this->open($path));
        self::assertStringContainsString('enseigne TVA 10 %', $page);
        self::assertStringContainsString('Livraison TVA 0 %', $page);
        self::assertStringContainsString('Sans TVA : Livraison.', $page);
        $html = html_entity_decode((string) $this->open($path.'/edit')->getContent());
        self::assertMatchesRegularExpression('/TVA des lignes enregistrées : enseigne 10\s%, Livraison 0\s%\./u', $html, 'and where it is written');
        self::assertStringContainsString('Sans TVA : Livraison.', $html);

        // The store has a rate of its own.
        $this->vatAt(0.2);
        $page = $this->text($this->open($path));
        self::assertStringContainsString('enseigne TVA 10 %', $page, 'the closest one');
        self::assertStringContainsString('Livraison TVA 20 %', $page);
        self::assertStringNotContainsString('Sans TVA', $page);

        // Or charges none: nothing to warn of. Nor of an export.
        foreach ([fn (Quote $quote) => $quote->getStore()->setChargesVat(false), fn (Quote $quote) => $quote->setCountry('JP')->getStore()->setChargesVat(true)] as $exempt) {
            $this->entityManager->clear();
            $exempt($this->entityManager->find(Quote::class, $quote->getId()));
            $this->entityManager->flush();
            $page = $this->text($this->open($path));
            self::assertStringContainsString('Livraison TVA 0 %', $page);
            self::assertStringNotContainsString('Sans TVA', $page);
        }
    }

    /** A blank left where the seller's VAT number goes is not frozen on an invoice: said, and no number taken. */
    public function testAnInvoiceIsNotIssuedWithTheSellersVatNumberStillToSupply(): void
    {
        $this->signInToTheBackOffice('fr');
        $first = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $issued = self::getContainer()->get(Invoices::class)->issue($first);
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $this->store()->setVatNumber('[N° TVA à fournir]');
        $this->entityManager->flush();

        self::assertNotNull($this->press($order, 'invoice'));
        $page = $this->text($this->open('/admin/orders'));
        self::assertStringContainsString('le numéro de TVA ([N° TVA à fournir])', $page, 'what is missing');
        self::assertNull(self::getContainer()->get(Invoices::class)->of($this->kept($order)));

        // Neither is the first one cancelled for a new one that could not be issued.
        $invoices = self::getContainer()->get(Invoices::class);
        try {
            $invoices->reissue($this->entityManager->find(Invoice::class, $issued->getId()));
            self::fail('refused');
        } catch (\LogicException) {
        }
        self::assertNotNull($invoices->of($this->kept($first)), 'its invoice still stands');

        $order = $this->kept($order);
        $order->getStore()->setVatNumber('FR40123456789');
        $this->entityManager->flush();
        self::assertSame($issued->getSequence() + 1, $invoices->issue($order)->getSequence(), 'the next number: none was lost');
    }

    /** An invoice that should have issued itself and could not: the back office says which, and what to supply. */
    public function testAnInvoiceThatDidNotIssueItselfIsSaid(): void
    {
        $this->signInToTheBackOffice('fr');
        $unissued = new UnissuedInvoices($this->unitOfWork, self::getContainer()->get(Invoices::class), self::getContainer()->get('translator'), true);
        self::getContainer()->set(UnissuedInvoices::class, $unissued);
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $awaited = $this->awaited();
        self::assertNull($unissued->warning(), 'a complete seller: nothing to say');
        self::assertStringNotContainsString('Pas encore de facture', $this->text($this->open('/admin/orders/'.$order->getId())));

        $order = $this->kept($order);
        $order->getStore()->setVatNumber('[N° TVA à fournir]');
        $this->entityManager->flush();

        foreach (['/admin/orders', '/admin/invoices'] as $path) {
            $page = $this->text($this->open($path));
            self::assertMatchesRegularExpression('/Commandes payées sans leur facture[^:]*: '.preg_quote($order->getReference(), '/').'\. .*le numéro de TVA \(\[N° TVA à fournir\]\)/', $page, $path);
        }
        $page = $this->text($this->open('/admin/orders/'.$order->getId()));
        self::assertMatchesRegularExpression('/Pas encore de facture .*le numéro de TVA \(\[N° TVA à fournir\]\)/', $page, 'and its own page');
        self::assertStringNotContainsString('Pas encore de facture', $this->text($this->open('/admin/orders/'.$awaited->getId())), 'whose money has not come: no invoice is due');

        self::assertNull($unissued->warning([0]), 'the owner of another store is not told');
        self::assertNull((new UnissuedInvoices($this->unitOfWork, self::getContainer()->get(Invoices::class), self::getContainer()->get('translator')))->warning(), 'nor a shop that issues them by hand');
    }

    /** The screens of a French back office are in French. */
    public function testTheBackOfficesNotesAndStatesAreInTheReadersLanguage(): void
    {
        $this->signInToTheBackOffice('fr');
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $order->getTransactions()->first()->setNumber('T-'.$order->getId());
        self::getContainer()->get(Invoices::class)->issue($order);
        $payment = $this->payment('manual');
        $method = new ShippingMethod();
        $method->setLabel('Retrait');
        $method->setSlug('retrait-'.bin2hex(random_bytes(3)));
        $method->setTypeRate('RATE_FLAT');
        $method->setUnitPrice(0);
        $method->setDeliveryTime(0);
        $method->setShippingDelay(0);
        $this->entityManager->persist($method);
        $this->entityManager->flush();

        foreach (['/admin/payment-methods/'.$payment->getSlug().'/edit' => 'Paiement par « manual »', '/admin/shipping-methods/'.$method->getSlug().'/edit' => 'Sans transporteur', '/admin/shipping-methods' => 'prix fixe par commande', '/admin/invoices' => 'Émise', '/admin/transactions' => null] as $path => $said) {
            $response = $this->open($path);
            self::assertSame(200, $response->getStatusCode(), $path.': '.$this->said($response));
            $page = $this->text($response);
            if (null !== $said) {
                self::assertStringContainsString($said, $page, $path);
            }
            self::assertDoesNotMatchRegularExpression('/no carrier|not installed|Gateway "|\bissued\b|PAYMENT_|RATE_|taux fixe/', $page, $path);
        }
    }
}
