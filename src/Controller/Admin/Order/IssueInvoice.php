<?php

namespace Base\Marketplace\Controller\Admin\Order;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\OrderCrudController;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** An order whose money came has its invoice issued here, once; one that waits for it, by IssueInvoiceBeforePayment. */
#[CrudAction('/{entityId}/invoice', crud: OrderCrudController::class)]
final class IssueInvoice extends AbstractCrudAction
{
    public function __construct(private readonly Invoices $invoices, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var Order $order */
        $order = $this->findEntity($entityId);
        try {
            if (null === $order->getPaidAt()) {
                throw new \LogicException($this->translator->trans('@marketplace.invoice.admin.unpaid_order', ['{reference}' => (string) $order->getReference()]));
            }
            $invoice = $this->invoices->issue($order);
            $this->addFlash('success', $this->translator->trans('@marketplace.invoice.admin.issued', ['{number}' => $invoice->getNumber()]));
        } catch (\LogicException $e) {
            $this->addFlash('danger', $this->translator->trans('@marketplace.invoice.admin.refused', ['{message}' => $e->getMessage()]));
        }

        return $this->redirectToIndex();
    }
}
