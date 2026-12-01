<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Response;


/** Cancelled by a credit note. */
#[CrudAction('/{entityId}/credit', crud: InvoiceCrudController::class)]
final class Credit extends AbstractInvoiceAction
{
    public function __invoke(string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);

        return $this->attempt(function () use ($invoice) {
            $creditNote = $this->invoices->credit($invoice);

            return $this->translator->trans('@marketplace.invoice.admin.credited', ['{number}' => $creditNote->getNumber(), '{invoice}' => $invoice->getNumber()]);
        });
    }
}
