<?php

namespace Tests\Base\Marketplace\Service;

use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Enum\ProductAvailability;
use Base\Marketplace\Service\CartException;
use Base\Marketplace\Service\Checkout;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** The order an accepted quote becomes: what it holds is the seller's word, whatever the shelf says. */
final class QuoteOrderTest extends MarketplaceKernelTestCase
{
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
}
