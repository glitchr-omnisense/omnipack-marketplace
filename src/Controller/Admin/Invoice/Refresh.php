<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Response;


/** Where it stands on its gateway, asked again. */
#[CrudAction('/{entityId}/refresh', crud: InvoiceCrudController::class)]
final class Refresh extends AbstractInvoiceAction
{
    public function __invoke(string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);

        return $this->attempt(function () use ($invoice) {
            $this->invoices->refresh($invoice);

            return $this->translator->trans('@marketplace.invoice.admin.refreshed', ['{number}' => $invoice->getNumber(), '{status}' => $this->invoices->lifecycle($invoice) ?? '-']);
        });
    }
}
