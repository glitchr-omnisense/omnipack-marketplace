<?php

namespace Base\Marketplace\Service;

use Base\Contract\UnitOfWork;
use Base\Database\Repository\ServiceEntityRepository;
use Base\Database\UnitOfWorks;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Transaction;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Enum\QuoteStatus;

/**
 * An accepted quote is an agreement: its order was made of its lines and prices, which no longer change. The one thing
 * left is to withdraw it - the seller (Controller\Admin\Quote\Withdraw), or its client who gives it up
 * (Controller\Client\QuoteController::Decline) - and its waiting order goes with it. Never one whose money came.
 *
 * @internal
 */
class QuoteWithdrawal
{
    public function __construct(private readonly UnitOfWork $unitOfWork, private readonly Invoices $invoices)
    {
    }

    /** Whether the seller may no longer change it. */
    public static function isLocked(Quote $quote): bool
    {
        return \in_array($quote->getStatus(), [QuoteStatus::ACCEPTED, QuoteStatus::PAID], true);
    }

    /**
     * Whether it may be withdrawn: accepted, and its order - when it has one - not paid, sent nor done. So may one put to
     * paid by hand, as the back office once let, whose order had no money.
     */
    public static function isWithdrawable(Quote $quote): bool
    {
        $order = $quote->getOrder();
        if (null === $order) {
            // Marked by hand: there is nothing to undo but the word.
            return self::isLocked($quote);
        }

        return self::isLocked($quote) && null === $order->getPaidAt()
            && (!$order->isPaid() || $order->isPending() || $order->isCancelled())
            && !$order->getTransactions()->exists(static fn (int $i, Transaction $transaction): bool => $transaction->isPaid());
    }

    /**
     * Withdrawn, its waiting order and payments cancelled with it: the quote reads as declined, and may be written and
     * sent again.
     *
     * @return string|null why not, a key of @marketplace.quote.admin.*
     */
    public function withdraw(Quote $quote): ?string
    {
        return $this->unitOfWork->transactional(function () use ($quote): ?string {
            // Both rows locked and read again: the money may be coming in at this very moment.
            $this->lock($quote);
            $order = $quote->getOrder();
            if (null !== $order) {
                $this->lock($order);
            }
            if (!self::isWithdrawable($quote)) {
                return 'withdraw_refused';
            }
            if (null !== $order && null !== $this->invoices->of($order)) {
                return 'withdraw_invoiced';
            }

            if (null !== $order) {
                foreach ($order->getTransactions() as $transaction) {
                    if ($transaction->isWaiting()) {
                        $transaction->markAsCancelled();
                    }
                }
                $order->markAsCancelled();
            }
            $quote->setStatus(QuoteStatus::DECLINED);

            return null;
        });
    }

    private function lock(Quote|Order $record): void
    {
        $records = UnitOfWorks::repositories($this->unitOfWork)->of($record::class);
        \assert($records instanceof ServiceEntityRepository);
        $records->lockOneBy(['id' => $record->getId()]);
    }
}
