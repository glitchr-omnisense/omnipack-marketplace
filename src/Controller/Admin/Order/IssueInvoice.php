<?php

namespace Base\Marketplace\Controller\Admin\Order;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\OrderCrudController;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** An order paid (or waiting for its transfer) has its invoice issued here, once. */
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
            $invoice = $this->invoices->issue($order);
            $this->addFlash('success', $this->translator->trans('@marketplace.invoice.admin.issued', ['{number}' => $invoice->getNumber()]));
        } catch (\LogicException $e) {
            $this->addFlash('danger', $this->translator->trans('@marketplace.invoice.admin.refused', ['{message}' => $e->getMessage()]));
        }

        return $this->redirectToIndex();
    }
}
