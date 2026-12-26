<?php

namespace Tests\Base\Marketplace\Service;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Sales\Attribute\Action\PercentageAmountAdapter;
use Base\Marketplace\Entity\Sales\Attribute\DiscountAction;
use Base\Marketplace\Entity\Sales\Discount\Promotion;
use Base\Marketplace\Enum\ProductAvailability;
use Base\Marketplace\Service\CartException;
use Base\Marketplace\Service\Checkout;
use Base\Marketplace\Service\Invoices;
use Base\Marketplace\Service\Pricing;
use Tests\Base\Marketplace\Http\BackOfficeFormTrait;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** The order an accepted quote becomes: what it holds is the seller's word, whatever the shelf says. */
final class QuoteOrderTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    public function testAProductSoldInStoreOnlyIsPaidOnAnAcceptedQuote(): void
    {
        $sign = $this->goods('enseigne', 90000);
        $sign->setAvailability(ProductAvailability::INSTORE_ONLY);
        $order = $this->accepted($this->sentQuote(new QuoteLine($sign, 1, 85000)));

        $result = self::getContainer()->get(Checkout::class)->settle($order, $this->payment());

        self::assertTrue($result->isPaid());
        self::assertNotNull($order->getPaidAt());
    }

    public function testItIsStillNotBoughtOnlineWithoutAQuote(): void
    {
        $sign = $this->goods('enseigne', 90000);
        $order = $this->accepted($this->sentQuote(new QuoteLine($sign, 1, 85000)));
        $order->setQuoteReference(null);
        $sign->setAvailability(ProductAvailability::INSTORE_ONLY);

        $this->expectException(CartException::class);
        $this->expectExceptionMessage('cart.error.not_for_sale');
        self::getContainer()->get(Checkout::class)->settle($order, $this->payment());
    }

    public function testAFreeLineBearsTheVatOfTheQuotesStore(): void
    {
        $this->vatAt(0.20);

        $order = $this->accepted($this->sentQuote(new QuoteLine(null, 1, 45000, 1, 'Pose')));

        self::assertSame(9000, $order->getVatCharge());
        self::assertSame(54000, $order->getNetPrice());
    }

    /**
     * A product and two free lines (the transport, the fitting), 7 % off, an odd number of cents, two
     * rates of VAT: the quote's total, the order's, its page's and its invoice's are the same money.
     */
    public function testAMixedQuoteIsTheSameMoneyFromTheQuoteToTheInvoice(): void
    {
        $catalogue = $this->goods('panneau', 3333);
        $books = $this->goods('livret', 1999);
        $this->vatAt(0.20);
        $this->vatAt(0.055, $books);
        $quote = $this->sentQuote(
            new QuoteLine($catalogue, 7, 3333),
            new QuoteLine($books, 13, 1999),
            new QuoteLine(null, 1, 4567, 1, 'Transport'),
            new QuoteLine(null, 3, 12345, 1, 'Pose, à l\'heure'),
        )->setDiscountPercent(7);
        $this->entityManager->flush();

        $order = $this->accepted($quote);

        [$panels, $booklets, $transport, $fitting] = $order->getItems()->getValues();
        self::assertSame($quote->getTotal(), $order->getSalePrice(), 'the quote\'s total, to the cent');
        foreach ([[$panels, 0.20], [$booklets, 0.055], [$transport, 0.20], [$fitting, 0.20]] as [$item, $rate]) {
            self::assertSame((int) round($item->getSalePrice() * $rate), $item->getVatCharge(), $item->getComment().': the VAT of the quote\'s store');
        }
        self::assertSame([0.055, 0.2], self::getContainer()->get(Pricing::class)->vatRatesOf($order));
        self::assertNull($transport->getProduct()->getStore(), 'a free line is never listed');

        self::getContainer()->get(Checkout::class)->settle($order, $this->payment());
        $reference = $order->getReference();
        $this->entityManager->clear();
        $order = $this->entityManager->getRepository(Order::class)->findOneBy(['reference' => $reference]);
        $invoice = self::getContainer()->get(Invoices::class)->issue($order);

        $totals = $invoice->getTotals();
        self::assertSame($quote->getTotal(), $totals['total_without_vat']);
        self::assertSame($order->getVatCharge(), $totals['vat']);
        self::assertSame($order->getNetPrice(), $totals['total']);
        self::assertSame([5.5, 20.0], array_map(floatval(...), array_column($totals['vat_breakdown'], 'rate')), 'one line of VAT for each rate');
        self::assertSame($order->getNetPrice(), $order->getTotalPaid(), 'what was asked for at the payment');

        // Its page: the same three amounts.
        $this->signIn($order->getCustomer());
        $page = html_entity_decode(strip_tags((string) $this->open('/commandes/'.$reference)->getContent()));
        foreach ([$quote->getTotal(), $order->getVatCharge(), $order->getNetPrice()] as $cents) {
            // 1,234.56 in English, 1 234,56 in French: whichever the page is in.
            $amount = strtr(number_format($cents / 100, 2), ['.' => '[.,]', ',' => '\D{0,2}']);
            self::assertMatchesRegularExpression('/(?<!\d)'.$amount.'(?!\d)/u', $page);
        }
    }

    /** @return iterable<string, array{string, ?string, array{string, ?string, string, string}}> typed, country, [street, affix, postcode, city] */
    public static function typedAddresses(): iterable
    {
        yield 'a number of four digits in the street' => ["1250 chemin des Vignes\n67140 Barr", 'FR', ['1250 chemin des Vignes', null, '67140', 'Barr']];
        yield 'four lines' => ["Atelier Durand\n1250 route de Colmar\nBâtiment B\n67140 Barr", 'FR', ['Atelier Durand', '1250 route de Colmar, Bâtiment B', '67140', 'Barr']];
        yield 'five digits in the street, no country' => ["12500 route de Colmar\n67140 Barr", null, ['12500 route de Colmar', null, '67140', 'Barr']];
        yield 'on one line' => ['12 rue des Tonneliers, 67000 Strasbourg', 'FR', ['12 rue des Tonneliers', null, '67000', 'Strasbourg']];
        yield 'on one line, without a comma' => ['1250 rue des Tonneliers 67000 Strasbourg', 'FR', ['1250 rue des Tonneliers', null, '67000', 'Strasbourg']];
        yield 'on one line, the country after it' => ['12 rue des Tonneliers, 67000 Strasbourg, France', null, ['12 rue des Tonneliers', 'France', '67000', 'Strasbourg']];
        yield 'a post office box' => ["3 quai Haut\nCS 40012 67070 Strasbourg cedex 9", 'FR', ['3 quai Haut', 'CS 40012', '67070', 'Strasbourg cedex 9']];
        yield 'a line after the town' => ["3 quai Haut\n67000 Strasbourg\nSonner deux fois", 'FR', ['3 quai Haut', 'Sonner deux fois', '67000', 'Strasbourg']];
        yield 'a street without its town' => ["1250 chemin des Vignes\nPortail vert", 'FR', ['1250 chemin des Vignes', 'Portail vert', '', '']];
        yield 'a street called by its place only' => ['1250 Les Vignes', 'FR', ['1250 Les Vignes', null, '', '']];
        yield 'the town of Rue' => ["2 place du Marché\n80120 Rue", 'FR', ['2 place du Marché', null, '80120', 'Rue']];
        yield 'Switzerland' => ["1250 Rue du Lac\nCH-8001 Zürich", 'CH', ['1250 Rue du Lac', null, '8001', 'Zürich']];
        yield 'Belgium' => ["Rue Haute 12\n1000 Bruxelles", 'BE', ['Rue Haute 12', null, '1000', 'Bruxelles']];
        yield 'none' => ['', 'FR', ['', null, '', '']];
    }

    /** @dataProvider typedAddresses */
    public function testTheDeliveryAddressIsReadInTheLinesTyped(string $typed, ?string $country, array $expected): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000))->setDeliveryAddress($typed)->setCountry($country);

        $address = $this->accepted($quote)->getShippingAddress();

        self::assertSame($expected, [(string) $address->getStreetAddress(), $address->getAffix(), (string) $address->getZipCode(), (string) $address->getCity()]);
    }

    public function testTheShopsPromotionsLeaveAQuotesPricesAlone(): void
    {
        $quote = $this->sentQuote(new QuoteLine($this->goods('panneau', 10000), 1, 10000));
        $adapter = new PercentageAmountAdapter('Percentage', 'action-'.bin2hex(random_bytes(3)));
        $this->entityManager->persist($adapter);
        $promotion = (new Promotion())->setLabel('Soldes');
        $promotion->setValidAt(new \DateTimeImmutable('-1 day'));
        $promotion->setExpiredAt(new \DateTimeImmutable('+1 day'));
        $promotion->setPriority(1);
        $action = new DiscountAction($adapter);
        $action->setValue(0.5);
        $promotion->addAction($action);
        $this->entityManager->persist($promotion);
        $this->entityManager->flush();

        try {
            self::assertSame(10000, $this->accepted($quote)->getSalePrice() - $quote->getOrder()->getDiscountCharge());
        } finally {
            $this->entityManager->remove($promotion);
            $this->entityManager->flush();
        }
    }
}
