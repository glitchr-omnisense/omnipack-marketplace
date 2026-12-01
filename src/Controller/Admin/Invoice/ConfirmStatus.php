<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


/**
 * A status sent whose outcome is unknown, settled by a person who looked on the platform:
 * « taken » (it is there) marks it sent; otherwise it is sent again now, once.
 */
#[CrudAction('/{entityId}/status', crud: InvoiceCrudController::class)]
final class ConfirmStatus extends AbstractInvoiceAction
{
    public function __invoke(Request $request, string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);
        $index = $request->request->getInt('index');
        $taken = $request->request->getBoolean('taken');
        $status = $this->invoices->unknownStatuses($invoice)[$index]['status'] ?? null;

        return $this->attempt(function () use ($invoice, $index, $taken, $status) {
            if (null === $status) {
                throw new \LogicException($this->translator->trans('@marketplace.invoice.admin.status_nothing_to_confirm', ['{number}' => $invoice->getNumber()]));
            }
            $label = $this->translator->trans('@marketplace.invoice.lifecycle.'.$status);
            if (!$this->invoices->confirmStatus($invoice, $index, $taken)) {
                // Not sent again: the gateway's answer, kept on the status and said on the page.
                throw new \LogicException($this->translator->trans('@marketplace.invoice.admin.status_not_sent', ['{status}' => $label, '{error}' => $this->invoices->pendingError($invoice, $index) ?? '-']));
            }

            return $this->translator->trans($taken ? '@marketplace.invoice.admin.status_confirmed' : '@marketplace.invoice.admin.status_resent', ['{status}' => $label, '{number}' => $invoice->getNumber()]);
        }, $invoice);
    }
}
