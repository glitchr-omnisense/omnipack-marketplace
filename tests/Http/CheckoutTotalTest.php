<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Method\ShippingMethod;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Sales\Attribute\Action\PercentageAmountAdapter;
use Base\Marketplace\Entity\Sales\Attribute\DiscountAction;
use Base\Marketplace\Entity\Sales\Discount\Promotion;
use Base\Marketplace\Entity\Sales\Region;
use Base\Marketplace\Entity\Store;
use Base\Marketplace\Enum\ProductKind;
use Base\Marketplace\Enum\ShippingRate;
use Base\Marketplace\Service\Invoices;
use Base\Marketplace\Service\Pricing;
use Symfony\Component\HttpFoundation\Response;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\Service\TransmissionSchemaTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * The total read before paying is the one paid: each way to deliver the order says what it comes to with it, computed as
 * the order's and its invoice's are, in the page itself - no script changes it.
 */
final class CheckoutTotalTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;
    use TransmissionSchemaTrait;

    private function method(string $label, int $price, string $currency = 'EUR', string $rate = ShippingRate::FLAT_RATE): ShippingMethod
    {
        $method = new ShippingMethod();
        $method->setSlug('way-'.bin2hex(random_bytes(3)))->setLabel($label)->setTypeRate($rate)->setUnitPrice($price)->setCurrency($currency)->setShippingDelay(1)->setDeliveryTime(2);
        $this->entityManager->persist($method);
        $this->entityManager->flush();

        return $method;
    }

    /** Two panels at 180.00 before VAT, in the basket. */
    private function cart(string $currency = 'EUR'): Order
    {
        $order = new Order($this->store()->setCurrency($currency));
        $order->setCustomer($this->user('buyer'));
        $order->setRegion($this->region);
        $order->setCurrency($currency);
        $panel = $this->goods('panneau', 18000);
        $panel->setCurrency($currency);
        $item = new Order\OrderItem($panel, 2);
        $order->addItem($item);
        $this->entityManager->persist($order);
        $this->entityManager->persist($item);
        $this->entityManager->flush();
        $this->signIn($order->getCustomer());

        return $order;
    }

    private function page(Order $order): string
    {
        $response = $this->open('/panier/'.$order->getId().'/commander');
        self::assertSame(200, $response->getStatusCode(), substr(strip_tags((string) $response->getContent()), 0, 800));

        return (string) $response->getContent();
    }

    /** What the page says the order comes to with this way to deliver it: the lines right after its button. */
    private function with(ShippingMethod $method, string $page): string
    {
        self::assertSame(1, preg_match('~<label class="marketplace-method">\s*<input type="radio" name="shipping" value="'.$method->getId().'".*?</label>\s*<div class="marketplace-delivery-total">(.*?)</div>~s', $page, $block), $method->getLabel().' says its total');

        return $this->read($block[1]);
    }

    /** The lines of a list, a space between a label and its amount. */
    private function read(string $html): string
    {
        return $this->text(new Response(str_replace(['<li', '</span>'], [' <li', '</span> '], $html)));
    }

    /** What is above the form. */
    private function above(string $page): string
    {
        return $this->read(strstr($page, '<form method="post" class="marketplace-methods', true) ?: '');
    }

    private function pay(Order $order, string $page, ?ShippingMethod $method = null): Order
    {
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page, $token));
        self::assertSame(1, preg_match('/<input type="radio" name="method" value="(\d+)"/', $page, $payment));
        $response = $this->ask('/panier/'.$order->getId().'/commander', ['_token' => $token[1], 'method' => $payment[1]] + ($method ? [
            'shipping' => $method->getId(),
            'address' => ['name' => 'Camille Durand', 'street' => '3 quai Haut', 'zip' => '67000', 'city' => 'Strasbourg', 'country' => 'FR'],
        ] : []));
        self::assertStringContainsString('/commandes/', (string) $response->headers->get('Location'), $this->text($response));

        return $this->again($order);
    }

    private function again(Order $order): Order
    {
        $this->entityManager->clear();
        self::getContainer()->get(Pricing::class)->reset();
        $this->store = $this->entityManager->find(Store::class, $this->store()->getId());
        $this->region = $this->entityManager->find(Region::class, $this->region->getId());

        return $this->entityManager->find(Order::class, $order->getId());
    }

    public function testEachDeliverySaysTheTotalPaidWithIt(): void
    {
        $this->createTransmissionSchema();
        $this->vatAt(0.2);
        $this->payment();
        $parcel = $this->method('Colis suivi', 1490);
        $byTheUnit = $this->method('Express', 990, 'EUR', ShippingRate::PRIORITY_RATE);
        $collected = $this->method('Retrait', 0);
        $abroad = $this->method('Yamato', 1500, 'JPY');

        foreach ([
            [$parcel, 'Shipping : Colis suivi €14.90 incl. VAT Total excl. VAT €372.42 VAT (20 %) €74.48 Total incl. VAT €446.90', [37242, 7448, 44690]],
            [$byTheUnit, 'Shipping : Express €19.80 incl. VAT Total excl. VAT €376.50 VAT (20 %) €75.30 Total incl. VAT €451.80', [37650, 7530, 45180]],
            [$collected, 'Shipping : Retrait €0.00 incl. VAT Total excl. VAT €360.00 VAT (20 %) €72.00 Total incl. VAT €432.00', [36000, 7200, 43200]],
        ] as [$method, $said, $amounts]) {
            $order = $this->cart();
            $page = $this->page($order);
            self::assertSame($said, $this->with($method, $page));
            self::assertStringNotContainsString('value="'.$abroad->getId().'"', (string) preg_replace('~name="method".*?>~', '', $page), 'nor one in another currency');
            // Nowhere the total of an order that is not delivered: the lines alone above.
            self::assertDoesNotMatchRegularExpression('~Total~', $this->above($page), 'no other total');

            // Reading the page chooses nothing.
            $kept = $this->again($order);
            self::assertSame([null, 0, 43200], [$kept->getShippingMethod(), $kept->getShippingCharge(), $kept->getNetPrice()]);

            $paid = $this->pay($order, $page, $method);
            self::assertSame($amounts[2], $paid->getNetPrice(), 'what is paid');
            self::assertSame($amounts[2], $paid->getTransactions()->first()->getTotalAmount());
            $totals = self::getContainer()->get(Invoices::class)->issue($paid)->getTotals();
            self::assertSame($amounts, [$totals['total_without_vat'], $totals['vat'], $totals['total']], 'and invoiced');
        }
    }

    /** The one ticked is the order's, chosen before a payment that did not go through; what it costs is today's. */
    public function testTheDeliveryChosenBeforeIsTheOneTicked(): void
    {
        $this->payment();
        $this->method('Retrait', 0);
        $parcel = $this->method('Colis suivi', 1490);
        $order = $this->cart();
        $order->setShippingMethod($parcel)->setShippingCharge(990);
        $this->entityManager->flush();

        $page = $this->page($order);
        self::assertSame(1, preg_match_all('~<input type="radio" name="shipping" value="(\d+)" checked~', $page, $ticked));
        self::assertSame((string) $parcel->getId(), $ticked[1][0]);
        self::assertSame('Shipping : Colis suivi €14.90 Total €374.90', $this->with($parcel, $page));
        self::assertSame(37490, $this->pay($order, $page, $parcel)->getNetPrice());

        // One the shop no longer offers this order: another is ticked, never none.
        $order = $this->cart();
        $order->setShippingMethod($this->method('Yamato', 1500, 'JPY'))->setShippingCharge(1500);
        $this->entityManager->flush();
        self::assertSame(1, preg_match_all('~<input type="radio" name="shipping" value="\d+" checked~', $this->page($order)));
    }

    public function testAPromotionIsInTheTotal(): void
    {
        $this->vatAt(0.2);
        $this->payment();
        $parcel = $this->method('Colis suivi', 1490);
        $adapter = new PercentageAmountAdapter('Percentage', 'action-'.bin2hex(random_bytes(3)));
        $this->entityManager->persist($adapter);
        $promotion = (new Promotion())->setLabel('Soldes');
        $promotion->setValidAt(new \DateTimeImmutable('-1 day'));
        $promotion->setExpiredAt(new \DateTimeImmutable('+1 day'));
        $promotion->setPriority(1);
        $action = new DiscountAction($adapter);
        $action->setValue(0.1);
        $promotion->addAction($action);
        $this->entityManager->persist($promotion);
        $this->entityManager->flush();

        try {
            $order = $this->cart();
            $page = $this->page($order);
            self::assertStringContainsString('Discount − €36.00 incl. VAT Shipping : Colis suivi €14.90 incl. VAT', $this->with($parcel, $page));
            self::assertStringEndsWith('Total incl. VAT €410.90', $this->with($parcel, $page));
            self::assertSame(41090, $this->pay($order, $page, $parcel)->getNetPrice());
        } finally {
            $this->entityManager->clear();
            $this->entityManager->remove($this->entityManager->find(Promotion::class, $promotion->getId()));
            $this->entityManager->flush();
        }
    }

    public function testInAnotherCurrency(): void
    {
        $this->payment();
        $method = $this->method('Overseas', 1500, 'USD');
        $order = $this->cart('USD');

        $page = $this->page($order);

        self::assertSame('Shipping : Overseas US$15.00 Total US$375.00', $this->with($method, $page));
        self::assertSame(37500, $this->pay($order, $page, $method)->getNetPrice());
    }

    /** Nothing to deliver, or the order of a quote whose delivery is one of its lines: one total, at the top as before. */
    public function testWithoutADeliveryToChooseTheTotalIsAtTheTop(): void
    {
        $this->payment();
        $this->method('Colis suivi', 1490);
        $service = $this->cart();
        foreach ($service->getItems() as $item) {
            $item->getProduct()->setKind(ProductKind::CREDIT_PACK);
        }
        $this->entityManager->flush();
        $page = $this->page($service);
        self::assertStringNotContainsString('marketplace-delivery-total', $page);
        self::assertStringContainsString('Total €360.00', $this->above($page));

        $quoted = $this->accepted($this->sentQuote(new QuoteLine(null, 1, 45000, 1, 'Enseigne'), new QuoteLine(null, 1, 5000, 1, 'Livraison')));
        $this->signIn($quoted->getCustomer());
        $page = $this->page($quoted);
        self::assertStringNotContainsString('marketplace-delivery-total', $page);
        self::assertStringContainsString('Total €500.00', $this->above($page));
    }
}
