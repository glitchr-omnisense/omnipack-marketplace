<?php

namespace Tests\Base\Marketplace\Http;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Method\ShippingMethod;
use Base\Marketplace\Enum\ShippingRate;
use Base\Marketplace\Service\Checkout;
use Base\Marketplace\Service\Invoices;
use Base\Marketplace\Service\Pricing;
use Base\Marketplace\Service\Shipping;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\Service\TransmissionSchemaTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/**
 * A parcel's charge is what the customer pays, VAT included: the basket, the checkout, the order's page, the back
 * office, the confirmation and the invoice give the same three amounts.
 */
final class DeliveryChargeTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;
    use TransmissionSchemaTrait;

    /** 360.00 before VAT, delivered for 14.90. */
    private function cart(): Order
    {
        $method = new ShippingMethod();
        $method->setLabel('Colis suivi');
        $method->setSlug('colis-'.bin2hex(random_bytes(3)));
        $method->setCurrency('EUR');
        $method->setUnitPrice(1490);
        $method->setTypeRate(ShippingRate::FLAT_RATE);
        $method->setDeliveryTime(2);
        $method->setShippingDelay(1);
        $this->entityManager->persist($method);
        $order = new Order($this->store());
        $order->setCustomer($this->user('buyer'));
        $order->setRegion($this->region);
        $item = new Order\OrderItem($this->goods('panneau', 18000), 2);
        $order->addItem($item);
        $this->entityManager->persist($order);
        $this->entityManager->persist($item);
        $this->entityManager->flush();
        self::getContainer()->get(Pricing::class)->reprice($order);
        self::assertNull(self::getContainer()->get(Shipping::class)->apply($order, ['name' => 'Camille Durand', 'street' => '3 quai Haut', 'zip' => '67000', 'city' => 'Strasbourg', 'country' => 'FR'], $method->getId()));
        $this->entityManager->flush();

        return $order;
    }

    /** Read again: a page asked for in between has its own. */
    private function again(Order $order): Order
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Order::class, $order->getId());
    }

    /** @param list<string> $amounts */
    private function assertSays(array $amounts, string $text, string $where): void
    {
        foreach ($amounts as $amount) {
            // "372.42" in English, "372,42" in French.
            self::assertMatchesRegularExpression('/(?<!\d)'.strtr($amount, ['.' => '[.,]']).'(?!\d)/u', $text, "$where: $amount");
        }
        self::assertDoesNotMatchRegularExpression('/(?<!\d)374[.,]90(?!\d)/u', $text, "$where: the charge is not an amount before VAT");
    }

    public function testEveryPageSaysTheInvoicesNetVatAndTotal(): void
    {
        $this->createTransmissionSchema();
        $this->vatAt(0.20);
        $order = $this->cart();
        // 360.00 + 14.90 / 1.2; the VAT of both; what is paid.
        $amounts = ['14.90', '372.42', '74.48', '446.90'];
        $this->payment();

        $this->signIn($order->getCustomer());
        $this->assertSays($amounts, $this->text($this->open('/panier')), 'the basket');
        $checkout = $this->text($this->open('/panier/'.$order->getId().'/commander'));
        $this->assertSays($amounts, $checkout, 'the checkout');
        self::assertMatchesRegularExpression('/14[.,]90 (incl\. VAT|TTC)/u', $checkout, 'the charge says what it is');

        $order = $this->again($order);
        self::getContainer()->get(Checkout::class)->settle($order, $this->payment());
        $this->assertSays($amounts, $this->text($this->open('/commandes/'.$order->getReference())), 'the order\'s page');
        $order = $this->again($order);
        $mail = self::getContainer()->get('twig')->render('@Marketplace/email/order_confirmation.html.twig', ['order' => $order, 'consents' => [], 'terms_version' => null, 'link' => 'https://localhost/', 'email' => null]);
        $this->assertSays($amounts, html_entity_decode(strip_tags($mail)), 'the confirmation');

        $totals = self::getContainer()->get(Invoices::class)->issue($order)->getTotals();
        self::assertSame([37242, 7448, 44690], [$totals['total_without_vat'], $totals['vat'], $totals['total']]);

        $this->signInToTheBackOffice();
        $this->assertSays($amounts, $this->text($this->open('/admin/orders/'.$order->getId())), 'the back office');
    }

    public function testWithoutVatTheChargeIsSimplyAdded(): void
    {
        $order = $this->cart();
        $this->payment();
        $this->signIn($order->getCustomer());

        $page = $this->text($this->open('/panier/'.$order->getId().'/commander'));

        self::assertMatchesRegularExpression('/(?<!\d)374[.,]90(?!\d)/u', $page);
        self::assertDoesNotMatchRegularExpression('/14[.,]90 (incl|excl|TTC|HT)/u', $page);
    }

    public function testTheBackOfficeSaysThePriceTypedIsWhatTheCustomerPays(): void
    {
        $this->signInToTheBackOffice();

        $form = (string) $this->open('/admin/shipping-methods/new')->getContent();

        self::assertStringContainsString('Price incl. VAT', $form);
        self::assertStringContainsString('What the customer pays, VAT included', $form);
    }
}
