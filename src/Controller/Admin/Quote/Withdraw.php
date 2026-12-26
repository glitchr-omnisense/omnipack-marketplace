<?php

namespace Base\Marketplace\Controller\Admin\Quote;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\QuoteCrudController;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Service\QuoteWithdrawal;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** An accepted quote withdrawn by the seller, its waiting order cancelled with it. */
#[CrudAction('/{entityId}/withdraw', crud: QuoteCrudController::class)]
final class Withdraw extends AbstractCrudAction
{
    public function __construct(private readonly QuoteWithdrawal $withdrawal, private readonly TranslatorInterface $translator)
    {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var Quote $quote */
        $quote = $this->findEntity($entityId);
        $refusal = $this->withdrawal->withdraw($quote);
        $this->addFlash(null === $refusal ? 'success' : 'danger', $this->translator->trans('@marketplace.quote.admin.'.($refusal ?? 'withdrawn'), ['{reference}' => $quote->getReference(), '{email}' => $quote->getEmail()]));

        return $this->redirectToDetail($quote);
    }
}
