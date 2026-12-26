<?php

namespace Tests\Base\Marketplace\Http;

use Base\Admin\Config\Crud;
use Base\Entity\User;
use Base\Marketplace\Controller\Admin\Crud\OrderCrudController;
use Base\Marketplace\Entity\Invoice;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Address\ShippingAddress;
use Base\Marketplace\Entity\Order\Shipment;
use Base\Marketplace\Entity\Order\Transaction;
use Base\Marketplace\Entity\Product\OptionGroup;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Sales\Discount\Promotion;
use Base\Marketplace\Entity\Sales\Tax;
use Base\Marketplace\Entity\Store;
use Base\Marketplace\Enum\QuoteStatus;
use Base\Marketplace\Security\MarketplaceVoter;
use Base\Marketplace\Security\OwnStores;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\Service\TransmissionSchemaTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * The back office as the owner of a store has it - a member among a Store's
 * owners, no creator: the records of their own store are theirs to change,
 * another store's are not.
 */
final class StoreOwnerScreensTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use ShopFixtureTrait;
    use TransmissionSchemaTrait;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTransmissionSchema();
        $this->signInToTheBackOffice();
        $this->owner = $this->user('owner');
        $this->owner->setRoles(['ROLE_ADMIN']);
        $this->store()->addOwner($this->owner);
        $this->entityManager->flush();
        $this->signIn($this->owner);
    }

    /** Somebody else's shop: with it, no owner owns them all. */
    private function anotherStore(): Store
    {
        $store = new Store();
        $store->setTitle('Another shop');
        $store->setSlug('another-'.bin2hex(random_bytes(3)));
        $store->setCurrency('EUR');
        $store->addOwner($this->user('neighbour'));
        $this->entityManager->persist($store);
        $this->entityManager->flush();

        return $store;
    }

    private function quote(?Store $store = null, ?QuoteLine $line = null): Quote
    {
        $quote = (new Quote('D-'.bin2hex(random_bytes(4))))->setTitle('A window to fit')->setContactName('Camille Durand')->setEmail('camille@example.org')->setStatus(QuoteStatus::REQUESTED);
        $quote->setStore($store);
        if ($line) {
            $quote->addLine($line);
        }
        $this->entityManager->persist($quote);
        $this->entityManager->flush();

        return $quote;
    }

    private function mayPrice(object $record): bool
    {
        // Asked of a voter of its own: which stores there are changes from a test to the next.
        $voter = self::getContainer()->get(MarketplaceVoter::class);
        $voter->reset();

        return MarketplaceVoter::ACCESS_GRANTED === $voter->vote(new UsernamePasswordToken($this->owner, 'main', $this->owner->getRoles()), $record, [MarketplaceVoter::PRICING]);
    }

    public function testTheOwnerOpensAQuoteOfTheStoreAndPricesIt(): void
    {
        $quote = $this->quote($this->store());
        $path = '/admin/quotes/'.$quote->getId().'/edit';

        $page = $this->open($path);
        self::assertSame(200, $page->getStatusCode(), $this->said($page));

        $response = $this->send(['title' => 'A window, fitted'], $path);
        self::assertSame(302, $response->getStatusCode(), $this->said($response));
        $this->entityManager->clear();
        self::assertSame('A window, fitted', $this->entityManager->find(Quote::class, $quote->getId())->getTitle());
    }

    public function testAQuoteWithoutAStoreIsItsLinesStores(): void
    {
        $quote = $this->quote(null, new QuoteLine($this->goods('window', 90000), 1, 90000));
        $this->anotherStore();

        self::assertTrue($this->mayPrice($quote));
    }

    public function testAnotherStoresQuoteStaysClosed(): void
    {
        $quote = $this->quote($this->anotherStore());

        self::assertFalse($this->mayPrice($quote));
        self::assertSame(403, $this->open('/admin/quotes/'.$quote->getId().'/edit')->getStatusCode());
    }

    /** @return array{Order, Order} one of the owner's store, one of the neighbour's */
    private function twoOrders(): array
    {
        $mine = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $theirs = new Order($this->anotherStore());
        $theirs->setCustomer($this->user('customer'));
        $theirs->setRegion($this->region);
        $theirs->markAsPaidAt();
        $theirs->markAsConfirmed();
        $this->entityManager->persist($theirs);
        $this->entityManager->flush();

        return [$mine, $theirs];
    }

    private function post(string $path, string $action): int
    {
        return $this->ask($path, ['_token' => $this->actionToken($action)])->getStatusCode();
    }

    public function testTheOrdersListedAndOpenedAreTheOwnersStores(): void
    {
        [$mine, $theirs] = $this->twoOrders();

        $list = $this->text($this->open('/admin/orders'));
        self::assertStringContainsString($mine->getReference(), $list);
        self::assertStringNotContainsString($theirs->getReference(), $list);
        self::assertSame(200, $this->open('/admin/orders/'.$mine->getId())->getStatusCode());
        self::assertSame(403, $this->open('/admin/orders/'.$theirs->getId())->getStatusCode());
        self::assertSame(200, $this->ask('/commandes/'.$mine->getReference())->getStatusCode());
        self::assertSame(404, $this->ask('/commandes/'.$theirs->getReference())->getStatusCode());
        foreach (['invoice' => 'issueInvoice', 'invoice-before-payment' => 'issueInvoiceBeforePayment'] as $path => $action) {
            self::assertSame(403, $this->post('/admin/orders/'.$theirs->getId().'/'.$path, $action), $path);
        }
        self::assertNull(self::getContainer()->get(Invoices::class)->of($this->entityManager->find(Order::class, $theirs->getId())));
        self::assertSame(302, $this->post('/admin/orders/'.$mine->getId().'/invoice', 'issueInvoice'));
        self::assertNotNull(self::getContainer()->get(Invoices::class)->of($this->entityManager->find(Order::class, $mine->getId())));
    }

    public function testTheInvoicesPaymentsAndParcelsOfAnotherStoreStayTheirs(): void
    {
        [$mine, $theirs] = $this->twoOrders();
        foreach ([$mine, $theirs] as $n => $order) {
            $payment = $order->getTransactions()->first() ?: new Transaction();
            $payment->setNumber('PAY-'.$n)->setTotalAmount(1900);
            $payment->setCurrencyCode('EUR');
            $order->addTransaction($payment);
            $this->entityManager->persist($payment);
        }
        $this->entityManager->flush();
        $invoice = self::getContainer()->get(Invoices::class)->issue($theirs);

        self::assertStringNotContainsString($invoice->getNumber(), $this->text($this->open('/admin/invoices')));
        self::assertSame(403, $this->open('/admin/invoices/'.$invoice->getId())->getStatusCode());
        self::assertSame(403, $this->post('/admin/invoices/'.$invoice->getId().'/credit', 'credit'));
        self::assertSame(403, $this->ask('/factures/'.$invoice->getNumber())->getStatusCode(), 'nor its document');
        $payments = $this->text($this->open('/admin/transactions'));
        self::assertStringContainsString('PAY-0', $payments);
        self::assertStringNotContainsString('PAY-1', $payments);
    }

    public function testTheParcelsToSendAreTheOwnersStores(): void
    {
        [$mine, $theirs] = $this->twoOrders();
        foreach ([$mine, $theirs] as $order) {
            $address = new ShippingAddress('Camille Durand');
            $address->setStreetAddress('3 quai Haut')->setZipCode('67000')->setCity('Strasbourg')->setCountry('FR');
            $address->setOrder($order);
            $order->setShippingAddress($address);
            $this->entityManager->persist($address);
        }
        $this->entityManager->flush();

        $page = (string) $this->open('/admin/commandes/a-expedier')->getContent();
        self::assertStringContainsString($mine->getReference(), $page);
        self::assertStringNotContainsString($theirs->getReference(), $page);
        self::assertSame(1, preg_match('~name="_token" value="([^"]+)"~', $page, $token));
        self::assertSame(403, $this->ask('/commandes/'.$theirs->getReference().'/livree', ['_token' => $token[1]])->getStatusCode());
        self::assertSame(302, $this->ask('/commandes/'.$mine->getReference().'/livree', ['_token' => $token[1]])->getStatusCode());
    }

    public function testAnotherStoresQuotesAreNeitherListedNorSent(): void
    {
        $other = $this->anotherStore();
        $mine = $this->quote($this->store());
        $asked = $this->quote(null, new QuoteLine($this->goods('window', 90000), 1, 90000));
        $theirs = $this->quote($other, new QuoteLine(null, 1, 90000, 1, 'A window'));

        $list = $this->text($this->open('/admin/quotes'));
        self::assertStringContainsString($mine->getReference(), $list);
        self::assertStringContainsString($asked->getReference(), $list, 'asked about one of the store\'s products');
        self::assertStringNotContainsString($theirs->getReference(), $list);
        self::assertSame(403, $this->open('/admin/quotes/'.$theirs->getId())->getStatusCode());
        self::assertSame(403, $this->post('/admin/quotes/'.$theirs->getId().'/send', 'send'));
        $this->entityManager->clear();
        self::assertSame(QuoteStatus::REQUESTED, $this->entityManager->find(Quote::class, $theirs->getId())->getStatus());
    }

    public function testAQuoteIsNotGivenToAnotherStore(): void
    {
        $other = $this->anotherStore();
        $quote = $this->quote($this->store());
        [$html] = $this->form('/admin/quotes/'.$quote->getId().'/edit');
        $name = preg_match('~name="crud_form\[store\]\[choice\]~', $html) ? ['choice' => (string) $other->getId()] : (string) $other->getId();

        $response = $this->send(['store' => $name], '/admin/quotes/'.$quote->getId().'/edit');

        self::assertSame(422, $response->getStatusCode(), $this->said($response));
        self::assertStringContainsString('Choose one of your stores', (string) $response->getContent());
        $this->entityManager->clear();
        self::assertSame($this->store->getId(), $this->entityManager->find(Quote::class, $quote->getId())->getStore()->getId());

        // Written by the owner of one of the stores, it is that store's.
        self::assertSame(302, $this->send(['title' => 'A door', 'contactName' => 'Sam', 'email' => 'sam@example.org'], '/admin/quotes/new')->getStatusCode());
        self::assertSame($this->store->getId(), $this->entityManager->getRepository(Quote::class)->findOneBy(['title' => 'A door'])->getStore()?->getId());
    }

    /** An application's rule of its own: its staff read the shop, whose owners they are not. */
    public function testStaffWithoutAStoreReadThemAllWhereTheApplicationLetsThem(): void
    {
        [$mine, $theirs] = $this->twoOrders();
        $own = self::getContainer()->get(OwnStores::class);
        $staff = $this->user('staff');
        $staff->setRoles(['ROLE_ADMIN']);
        $this->entityManager->flush();
        $tokens = self::getContainer()->get('security.token_storage');

        $tokens->setToken(new UsernamePasswordToken($staff, 'main', $staff->getRoles()));
        self::assertNull($own->ids());
        self::assertTrue($own->hold($theirs));
        $tokens->setToken(new UsernamePasswordToken($this->owner, 'main', $this->owner->getRoles()));
        self::assertSame([$this->store()->getId()], $own->ids());
        self::assertTrue($own->hold($mine));
        self::assertFalse($own->hold($theirs));

        // A screen opened by a permission of the application's own is as it wants it.
        $screen = new class() extends OrderCrudController {
            public function configureCrud(Crud $crud): Crud
            {
                return parent::configureCrud($crud)->setEntityPermission('ROLE_ADMIN');
            }

            public function reads(): ?array
            {
                return $this->ownStoreIds();
            }
        };
        self::assertNull($screen->reads());
    }

    public function testTheOrdersOfTheStoreAndWhatHangsOnThemAreTheOwners(): void
    {
        $this->anotherStore();
        $mug = $this->goods();
        $order = $this->paidOrder($this->user('buyer'), [[$mug, 2]]);
        $invoice = self::getContainer()->get(Invoices::class)->issue($order);
        self::assertInstanceOf(Invoice::class, $invoice);
        $shipment = new Shipment();
        $order->addShipment($shipment);
        $options = (new OptionGroup())->setLabel('Colour')->setProduct($mug);

        foreach ([$order, $invoice, $shipment, $order->getTransactions()->first(), $options] as $record) {
            self::assertTrue($this->mayPrice($record), $record::class);
        }
        self::assertFalse($this->mayPrice(new Transaction()), 'a payment of no order');
    }

    public function testADiscountForEveryStoreIsTheirsWhoOwnThemAll(): void
    {
        foreach ($this->entityManager->getRepository(Store::class)->findAll() as $store) {
            $store->addOwner($this->owner);
        }
        $this->entityManager->flush();
        $everywhere = new Promotion();
        self::assertTrue($this->mayPrice($everywhere), 'the one shop there is: its owner may change what holds in all of them');
        self::assertFalse($this->mayPrice(new Tax()), 'a rate for everybody stays the creators\'');

        $this->anotherStore();
        self::assertFalse($this->mayPrice($everywhere), 'a second shop, somebody else\'s: it would be changed for them too');
    }
}
