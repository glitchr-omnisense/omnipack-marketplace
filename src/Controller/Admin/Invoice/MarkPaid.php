<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Response;


/** Marked paid. */
#[CrudAction('/{entityId}/paid', crud: InvoiceCrudController::class)]
final class MarkPaid extends AbstractInvoiceAction
{
    public function __invoke(string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);

        return $this->attempt(function () use ($invoice) {
            $this->invoices->markPaid($invoice);

            return $this->translator->trans('@marketplace.invoice.admin.marked_paid', ['{number}' => $invoice->getNumber()]);
        });
    }
}
