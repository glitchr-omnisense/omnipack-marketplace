<?php

namespace Base\Marketplace\Security;

use Base\Contract\UnitOfWork;
use Base\Database\Repository\ServiceEntityRepository;
use Base\Database\UnitOfWorks;
use Base\Marketplace\Entity\Store;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Whose orders, quotes, invoices, payments and parcels the person signed in reads, where there are several stores: an
 * owner of some of them, those stores' only. Everybody's for the creators, for who owns them all, and for who owns
 * none - staff to whom the application opened the screen by a rule of its own - or is given the others' records too
 * (a voter of the application's on MARKETPLACE_PRICING).
 *
 * @internal
 */
class OwnStores
{
    public function __construct(private readonly UnitOfWork $unitOfWork, private readonly Security $security)
    {
    }

    /** @return non-empty-list<int|string>|null the identifiers of their stores; null: every store's records are theirs to read */
    public function ids(): ?array
    {
        $user = $this->security->getUser();
        $id = null !== $user && method_exists($user, 'getId') ? $user->getId() : null;
        if (null === $id || $this->security->isGranted(MarketplaceVoter::MANAGE)) {
            return null;
        }
        $stores = UnitOfWorks::repositories($this->unitOfWork)->of(Store::class);
        \assert($stores instanceof ServiceEntityRepository);
        $own = array_values(array_unique(array_column($stores->findValuesBy(['id'], ['owners.id' => $id]), 'id')));
        if ([] === $own) {
            return null;
        }
        foreach (array_diff(array_column($stores->findValuesBy(['id']), 'id'), $own) as $other) {
            if (!$this->security->isGranted(MarketplaceVoter::PRICING, $stores->find($other))) {
                return $own;
            }
        }

        return null;
    }

    /** Whether a record - an order and what hangs on it, a quote - is one of theirs. */
    public function hold(object $record): bool
    {
        return null === $this->ids() || $this->security->isGranted(MarketplaceVoter::PRICING, $record);
    }
}
