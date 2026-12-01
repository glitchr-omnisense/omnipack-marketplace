<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Response;


/** Rejected by the platform, refused by the buyer: corrected by a credit note and a new invoice, never edited. */
#[CrudAction('/{entityId}/reissue', crud: InvoiceCrudController::class)]
final class Reissue extends AbstractInvoiceAction
{
    public function __invoke(string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);

        return $this->attempt(function () use ($invoice) {
            $reason = $this->invoices->lifecycle($invoice);
            ['credit_note' => $creditNote, 'invoice' => $new] = $this->invoices->reissue($invoice, $reason);

            return $this->translator->trans('@marketplace.invoice.admin.reissued', ['{credit}' => $creditNote->getNumber(), '{invoice}' => $invoice->getNumber(), '{new}' => $new?->getNumber() ?? '-']);
        });
    }
}
