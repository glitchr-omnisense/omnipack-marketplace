<?php

namespace Base\Marketplace\Invoice;

use Base\Contract\UnitOfWork;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Key;
use Base\Database\Repository\Finder\Parser;
use Base\Database\UnitOfWorks;
use Base\Marketplace\Entity\Invoice;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Enum\OrderState;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The invoices that should have issued themselves (marketplace.invoice.auto_issue) and were refused, the seller's
 * identity being incomplete: said in the back office, where only the log knew.
 *
 * @internal
 */
class UnissuedInvoices
{
    /** The latest orders looked at: a warning, not an inventory. */
    private const LATEST = 10;

    public function __construct(
        private readonly UnitOfWork $unitOfWork,
        private readonly Invoices $invoices,
        private readonly TranslatorInterface $translator,
        #[Autowire('%marketplace.invoice.auto_issue%')] private readonly bool $autoIssue = false,
    ) {
    }

    /**
     * What to tell the shop above its orders or its invoices; null when no paid order waits for its seller.
     *
     * @param list<int|string>|null $stores the identifiers of the stores to look at, null: all of them
     */
    public function warning(?array $stores = null): ?string
    {
        if (!$this->autoIssue) {
            return null;
        }
        $criteria = [
            Group::of(Parser::SEPARATOR_AND, Criterion::of('paidAt', null, Parser::OPTION_NOT_NULL)),
            Group::of(Parser::SEPARATOR_AND, Criterion::of('state', [OrderState::CANCEL, OrderState::REFUND], Parser::OPTION_NOT_EQUAL)),
            Criterion::notExists(Invoice::class, 'order'),
        ];
        if (null !== $stores) {
            $criteria[] = Group::of(Parser::SEPARATOR_AND, Criterion::of('store', Key::of($stores)));
        }
        $orders = $lacking = [];
        foreach (UnitOfWorks::repositories($this->unitOfWork)->of(Order::class)->findBy($criteria, ['id' => 'DESC'], self::LATEST) as $order) {
            if ($missing = $this->invoices->lacking($order)) {
                $orders[] = (string) $order->getReference();
                $lacking += array_combine($missing, $missing);
            }
        }

        // A flash is printed as HTML: what was typed in the seller's fields is text.
        return $orders ? $this->translator->trans('@marketplace.invoice.admin.not_issued', ['{orders}' => implode(', ', $orders), '{fields}' => htmlspecialchars(implode(', ', $lacking), \ENT_NOQUOTES)]) : null;
    }

    /** Why a paid order has no invoice; null when it has one, or may have it. */
    public function reason(Order $order): ?string
    {
        if (null === $order->getPaidAt() || $order->isCancelled() || $order->isRefunded() || null !== $this->invoices->of($order) || !($missing = $this->invoices->lacking($order))) {
            return null;
        }

        return $this->translator->trans('@marketplace.invoice.admin.seller_missing', ['{fields}' => implode(', ', $missing)]);
    }
}
