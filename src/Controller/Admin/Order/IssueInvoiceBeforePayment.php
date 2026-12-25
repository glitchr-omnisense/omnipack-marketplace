<?php

namespace Base\Marketplace\Controller\Admin\Order;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\OrderCrudController;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An order whose money has not come - a transfer awaited - has its invoice
 * issued all the same, by somebody's choice: it says what is to be paid and
 * by when, and is marked paid when the money comes.
 */
#[CrudAction('/{entityId}/invoice-before-payment', crud: OrderCrudController::class)]
final class IssueInvoiceBeforePayment extends AbstractCrudAction
{
    public function __construct(private readonly Invoices $invoices, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var Order $order */
        $order = $this->findEntity($entityId);
        try {
            if ($order->isCancelled()) {
                throw new \LogicException($this->translator->trans('@marketplace.invoice.admin.cancelled_order', ['{reference}' => (string) $order->getReference()]));
            }
            $invoice = $this->invoices->issue($order);
            $this->addFlash('success', $this->translator->trans('@marketplace.invoice.admin.issued', ['{number}' => $invoice->getNumber()]));
        } catch (\LogicException $e) {
            $this->addFlash('danger', $this->translator->trans('@marketplace.invoice.admin.refused', ['{message}' => $e->getMessage()]));
        }

        return $this->redirectToIndex();
    }
}
