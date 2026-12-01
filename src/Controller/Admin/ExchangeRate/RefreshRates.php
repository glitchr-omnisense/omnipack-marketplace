<?php

namespace Base\Marketplace\Controller\Admin\ExchangeRate;

use Base\Admin\Attribute\CrudAction;
use Base\Admin\Controller\AbstractCrudAction;
use Base\Marketplace\Controller\Admin\Crud\ExchangeRateCrudController;
use Base\Marketplace\Entity\Sales\Forex;
use Base\Marketplace\Service\ExchangeRates;
use Base\Marketplace\Service\ExchangeRatesException;
use Symfony\Component\HttpFoundation\Response;

/** One request for every pair; at most once an hour (ExchangeRates::MIN_INTERVAL). */
#[CrudAction(path: '/refresh', methods: ['POST'], crud: ExchangeRateCrudController::class)]
final class RefreshRates extends AbstractCrudAction
{
    public function __construct(private readonly ExchangeRates $rates)
    {
    }

    public function __invoke(): Response
    {
        try {
            $written = $this->rates->refresh();
            $this->addFlash('success', sprintf('%d taux mis à jour : %s.', \count($written), implode(', ', array_map(fn (Forex $forex) => $forex->getSource() . '/' . $forex->getTarget(), $written)) ?: '-'));
        } catch (ExchangeRatesException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToIndex();
    }
}
