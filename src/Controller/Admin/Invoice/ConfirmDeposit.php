<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Attribute\CrudAction;
use Base\Marketplace\Controller\Admin\Crud\InvoiceCrudController;
use Base\Marketplace\Entity\Invoice;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;


/**
 * A deposit whose outcome is unknown, settled by a person who checked on the platform, when
 * the platform cannot settle it (Invoices::awaitsConfirmation()): « deposited » with the flow
 * id the platform shows, kept as deposited; otherwise deposited again now, once.
 */
#[CrudAction('/{entityId}/deposit', crud: InvoiceCrudController::class)]
final class ConfirmDeposit extends AbstractInvoiceAction
{
    public function __invoke(Request $request, string $entityId): Response
    {
        /** @var Invoice $invoice */
        $invoice = $this->findEntity($entityId);
        $deposited = $request->request->getBoolean('deposited');
        $reference = trim($request->request->getString('reference'));

        return $this->attempt(function () use ($invoice, $deposited, $reference) {
            $this->invoices->confirmDeposit($invoice, $deposited, $reference);

            return $deposited
                ? $this->translator->trans('@marketplace.invoice.admin.deposit_confirmed', ['{number}' => $invoice->getNumber(), '{reference}' => $reference])
                : $this->translator->trans('@marketplace.invoice.admin.deposited_again', ['{number}' => $invoice->getNumber()]);
        }, $invoice);
    }
}
