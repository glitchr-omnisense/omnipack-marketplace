<?php

namespace Base\Marketplace\Controller\Admin\Invoice;

use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Entity\Invoice;
use Base\Marketplace\Service\Invoices;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the invoice's actions share: the invoices' service, the translator, and attempt() - the action run, what it
 * answers said in a flash (a refusal, a LogicException, said as one), then back to the invoice or to the list.
 */
abstract class AbstractInvoiceAction extends AbstractCrudAction
{
    public function __construct(protected readonly Invoices $invoices, protected readonly TranslatorInterface $translator)
    {
    }

    /**
     * @param callable(): string $do   the action, answering what to tell
     * @param Invoice|null       $back the invoice's own screen to go back to; the list otherwise
     */
    protected function attempt(callable $do, ?Invoice $back = null): Response
    {
        try {
            $this->addFlash('success', $do());
        } catch (\LogicException $e) {
            $this->addFlash('danger', $this->translator->trans('@marketplace.invoice.admin.refused', ['{message}' => $e->getMessage()]));
        }
        if (null !== $back?->getId()) {
            return $this->redirectToDetail($back->getId());
        }

        return $this->redirectToIndex();
    }
}
