<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Address\BillingAddress;
use Base\Marketplace\Entity\Order\Method\ShippingMethod;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Enum\PickupMode;
use Base\Marketplace\Enum\ShippingRate;
use Base\Marketplace\Service\Checkout;
use Base\Marketplace\Service\Shipping;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** The paid orders the shop has to send, hand over or carry out, and how each leaves the list. */
final class ShippingQueueTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signInToTheBackOffice();
        $this->signIn($this->user('staff')->setRoles(['ROLE_ADMIN']));
    }

    /** An order paid, going out by this method; in 0 days and by nobody, collected at the shop. */
    private function order(?string $carrier = null, ?string $trackingUrl = null, int $days = 2): Order
    {
        $method = new ShippingMethod();
        $method->setSlug('way-'.bin2hex(random_bytes(3)))->setLabel('A way out')->setTypeRate(ShippingRate::FLAT_RATE)
            ->setUnitPrice(0)->setCurrency('EUR')->setShippingDelay(0)->setDeliveryTime($days)->setGatewayName($carrier)->setTrackingUrl($trackingUrl);
        $this->entityManager->persist($method);
        $order = $this->paidOrder($this->user('buyer'), [[$this->goods(), 1]]);
        $address = new Order\Address\ShippingAddress('Camille Durand');
        $address->setStreetAddress('12 rue des Tonneliers')->setZipCode('67000')->setCity('Strasbourg')->setCountry('FR');
        $order->setShippingAddress($address)->setShippingMethod($method);
        $this->entityManager->flush();

        return $order;
    }

    /** The order's row in the queue, null when it is not there. */
    private function row(Order $order): ?string
    {
        $page = $this->open('/admin/commandes/a-expedier');
        self::assertSame(200, $page->getStatusCode(), substr(strip_tags((string) $page->getContent()), 0, 800));
        foreach (\array_slice(explode('<tr>', (string) $page->getContent()), 1) as $row) {
            if (str_contains($row, (string) $order->getReference())) {
                return $row;
            }
        }

        return null;
    }

    /** One of its forms, sent as the page prints it. */
    private function press(Order $order, string $action, array $typed = []): void
    {
        $path = '/commandes/'.$order->getReference().'/'.$action;
        self::assertSame(1, preg_match('~action="'.$path.'/?">.*?name="_token" value="([^"]+)"~s', (string) $this->row($order), $token), $action.' is offered');
        self::assertTrue($this->ask($path, ['_token' => $token[1]] + $typed)->isRedirection());
        $this->entityManager->clear();
    }

    private function kept(Order $order): Order
    {
        return $this->entityManager->find(Order::class, $order->getId());
    }

    public function testACarriersParcelAsksForItsNumber(): void
    {
        foreach ([$this->order('chronopost'), $this->order(null, 'https://suivi.example/{number}')] as $order) {
            self::assertMatchesRegularExpression('/name="tracking" required/', (string) $this->row($order));
            self::assertStringNotContainsString('/livree', (string) $this->row($order));

            $this->press($order, 'expedier');
            self::assertTrue($this->kept($order)->isConfirmed(), 'not without its number');

            $this->press($order, 'expedier', ['tracking' => 'XY123']);
            self::assertTrue($this->kept($order)->isBeingShipped());
            self::assertSame('XY123', $this->kept($order)->getShipments()->first()->getNumber());
            self::assertNull($this->row($order));
        }
    }

    public function testAnOrderCollectedAtTheShopIsDoneWithoutANumber(): void
    {
        $order = $this->order(days: 0);
        self::assertStringNotContainsString('/expedier', (string) $this->row($order), 'nothing is sent');

        $this->press($order, 'livree');

        self::assertTrue($this->kept($order)->isCompleted());
        self::assertNull($this->row($order));
    }

    /** The hand-over chosen by its buyer says it, whatever its method: collected, or sent all the same. */
    public function testTheHandOverChosenSaysWhetherItIsSent(): void
    {
        [$collected, $sent] = [$this->order('chronopost'), $this->order(days: 0)];
        $this->entityManager->persist(new Order\Pickup($collected, new \DateTimeImmutable('tomorrow')));
        $this->entityManager->persist(new Order\Pickup($sent, new \DateTimeImmutable('tomorrow'), PickupMode::SHIPPING));
        $this->entityManager->flush();

        self::assertStringNotContainsString('/expedier', (string) $this->row($collected));
        self::assertStringContainsString('/livree', (string) $this->row($collected));
        self::assertStringContainsString('/expedier', (string) $this->row($sent));
    }

    public function testALetterLeavesWithoutANumber(): void
    {
        $order = $this->order();
        self::assertStringNotContainsString('required', (string) $this->row($order));
        self::assertStringContainsString('/livree', (string) $this->row($order), 'or is done at once');

        $this->press($order, 'expedier');

        self::assertTrue($this->kept($order)->isBeingShipped());
        self::assertCount(0, $this->kept($order)->getShipments(), 'nothing to follow');
    }

    public function testAPaidFittingIsMarkedDoneAndLeavesTheList(): void
    {
        $order = $this->accepted($this->sentQuote(new QuoteLine(null, 1, 45000, 1, 'Pose')));
        self::getContainer()->get(Checkout::class)->settle($order, $this->payment());

        $row = (string) $this->row($order);
        self::assertStringContainsString((string) $order->getQuoteReference(), $row);
        self::assertStringNotContainsString('name="tracking"', $row);
        $this->press($order, 'livree');

        self::assertTrue($this->kept($order)->isCompleted());
        self::assertNull($this->row($order));
    }

    public function testTheOldestOrderWaitingIsNotLostBehindTheOthers(): void
    {
        $waiting = $this->order();
        $cart = fn () => (new Order($this->store()))->setCustomer($waiting->getCustomer())->setRegion($this->region);
        for ($n = 0; $n < 201; ++$n) {
            $this->entityManager->persist($cart());
        }
        $this->entityManager->flush();

        self::assertContains($waiting, self::getContainer()->get(Shipping::class)->queue());
        self::assertDoesNotMatchRegularExpression('/orders shown of/', $this->text($this->open('/admin/commandes/a-expedier')), 'none is left out');
    }

    /** Two hundred at most are listed: those left out are not passed over in silence. */
    public function testAListThatIsCutSaysSo(): void
    {
        $first = $this->order();
        $address = fn () => (new Order\Address\ShippingAddress('Camille Durand'))->setStreetAddress('12 rue des Tonneliers')->setZipCode('67000')->setCity('Strasbourg')->setCountry('FR');
        for ($n = 0; $n < 201; ++$n) {
            $order = (new Order($this->store()))->setCustomer($first->getCustomer())->setRegion($this->region);
            $order->setShippingAddress($address());
            $order->markAsConfirmed();
            $this->entityManager->persist($order);
        }
        $this->entityManager->flush();

        self::assertMatchesRegularExpression('/200 orders shown of 2\d\d:/', $this->text($this->open('/admin/commandes/a-expedier')));
    }

    /** The order of a quote that names no address: whom it is for is known, and said to be the billing address. */
    public function testAnOrderWithoutADeliveryAddressShowsTheBillingOne(): void
    {
        $order = $this->accepted($this->sentQuote(new QuoteLine(null, 1, 45000, 1, 'Pose')));
        $billing = new BillingAddress('Camille Durand');
        $billing->setStreetAddress('3 quai des Bateliers')->setZipCode('67000')->setCity('Strasbourg')->setCountry('FR');
        $order->setBillingAddress($billing);
        self::getContainer()->get(Checkout::class)->settle($order, $this->payment());
        $this->entityManager->flush();

        $row = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~<br>~', ' ', (string) $this->row($order)))));
        self::assertStringContainsString('3 quai des Bateliers 67000 Strasbourg', $row);
        self::assertStringContainsString('No delivery address: the billing one', $row);
        self::assertStringNotContainsString('the billing one', (string) $this->row($this->order()));
    }
}
