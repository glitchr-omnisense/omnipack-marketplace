<?php

namespace Tests\Base\Marketplace\Service;

use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\OrderItem;
use Base\Marketplace\Entity\Order\Transaction;
use Base\Marketplace\Enum\OrderState;
use Base\Marketplace\Service\Checkout;
use Tests\Base\Marketplace\Http\BackOfficeFormTrait;
use Tests\Base\Marketplace\MarketplaceKernelTestCase;
use Tests\Base\Marketplace\QuoteFixtureTrait;
use Tests\Base\Marketplace\ShopFixtureTrait;

/** A payment that did not happen: the order is a cart again, unless it is being paid another way. */
final class CheckoutCancelTest extends MarketplaceKernelTestCase
{
    use BackOfficeFormTrait;
    use QuoteFixtureTrait;
    use ShopFixtureTrait;

    /** Its card page open. */
    private function atTheCardPage(): Order
    {
        $order = new Order($this->store());
        $order->setCustomer($this->user('buyer'));
        $order->setRegion($this->region);
        $item = new OrderItem($this->goods(), 1);
        $order->addItem($item);
        $card = new Transaction();
        $card->setTotalAmount($order->getNetPrice());
        $card->setCurrencyCode('EUR');
        $order->addTransaction($card);
        $order->markAsPending();
        foreach ([$order, $item, $card] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();

        return $order;
    }

    public function testThePaymentCancelledTheOrderIsACartAgain(): void
    {
        $order = $this->atTheCardPage();
        self::getContainer()->get(Checkout::class)->cancel($order, $order->getTransactions()->first());

        self::assertSame(OrderState::CART, $order->getState());
    }

    public function testAnOldCardPageThatExpiresLeavesAnOrderPlacedWithATransfer(): void
    {
        $checkout = self::getContainer()->get(Checkout::class);
        $order = $this->atTheCardPage();
        $card = $order->getTransactions()->first();
        $checkout->cancel($order, $card);
        self::assertTrue($checkout->settle($order, $this->payment('manual'))->isPending());

        $checkout->cancel($order, $card);

        self::assertSame(OrderState::PENDING, $order->getState());
        self::assertTrue($order->getTransactions()->last()->isWaiting());
    }
}
