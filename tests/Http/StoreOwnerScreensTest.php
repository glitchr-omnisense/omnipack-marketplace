<?php

namespace Tests\Base\Marketplace\Http;

use Base\Entity\User;
use Base\Marketplace\Entity\Invoice;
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
use Base\Marketplace\Service\Invoices;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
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

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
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
