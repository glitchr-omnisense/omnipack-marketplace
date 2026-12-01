<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Response;


/** Sent to its buyer (by mail, or through its gateway). */
#[CrudAction('/{entityId}/send', crud: InvoiceCrudController::class)]
final class Send extends AbstractInvoiceAction
{
    public function __invoke(string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);

        return $this->attempt(function () use ($invoice) {
            $this->invoices->send($invoice);

            return $this->translator->trans('@marketplace.invoice.admin.sent', ['{number}' => $invoice->getNumber(), '{email}' => $invoice->getBuyer()['email'] ?? '']);
        });
    }
}
