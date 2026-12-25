<?php

namespace Base\Marketplace\EventListener;

use Base\Marketplace\Event\OrderPaidEvent;
use Base\Marketplace\Service\Invoices;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * marketplace.invoice.auto_issue: an order's invoice issued as soon as its
 * money is there (Order::getPaidAt(), not a payment announced). And, whatever
 * that setting says, an invoice issued before the payment is marked paid once
 * it came. An invoice that cannot be issued (the seller not configured, a
 * database that fails) does not undo the payment: it is said in the log, and
 * the back office issues it.
 */
final class InvoiceOnPaymentListener
{
    public function __construct(
        private readonly Invoices $invoices,
        #[Autowire('%marketplace.invoice.auto_issue%')] private readonly bool $autoIssue = false,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    #[AsEventListener(event: OrderPaidEvent::class, priority: -100)]
    public function __invoke(OrderPaidEvent $event): void
    {
        $order = $event->order;
        if (null === $order->getPaidAt()) {
            return;
        }
        $invoice = $this->invoices->of($order);
        if (null !== $invoice ? $invoice->isPaid() || $order->getTotalPaid() < $invoice->getTotal() : !$this->autoIssue) {
            return;
        }
        try {
            null !== $invoice ? $this->invoices->markPaid($invoice, \DateTimeImmutable::createFromInterface($order->getPaidAt())) : $this->invoices->issue($order);
        } catch (\Throwable $e) {
            $this->logger?->error('The invoice of the order {order} could not be issued or marked paid: {error}', ['order' => $order->getReference(), 'error' => $e->getMessage()]);
        }
    }
}
