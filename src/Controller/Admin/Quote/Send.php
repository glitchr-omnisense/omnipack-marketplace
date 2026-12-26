<?php

namespace Base\Marketplace\Controller\Admin\Quote;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\QuoteCrudController;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Service\QuoteSending;
use Symfony\Component\HttpFoundation\Response;

/** Sent: the client gets their link by mail, and may accept it until its date. */
#[CrudAction('/{entityId}/send', crud: QuoteCrudController::class)]
final class Send extends AbstractCrudAction
{
    public function __construct(private readonly QuoteSending $sending)
    {
    }

    public function __invoke(string $entityId): Response
    {
        /** @var Quote $quote */
        $quote = $this->findEntity($entityId);
        $this->addFlash(...$this->sending->send($quote));

        return $this->redirectToIndex();
    }
}
