<?php

namespace Base\Marketplace\Controller\Admin;

use Base\Admin\Config\Crud;
use Base\Admin\Filter\Filters;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Parser;
use Base\Marketplace\Security\MarketplaceVoter;
use Base\Marketplace\Security\OwnStores;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * A screen of what was sold (orders, quotes, invoices, payments, parcels) for the owner of some of the stores: it
 * lists their stores' records, and opens, or acts on, no other. A screen the application opened by a permission of its
 * own (Crud::setEntityPermission()) is as the application wants it.
 *
 * @internal
 */
trait OwnStoresTrait
{
    private OwnStores $ownStores;

    #[Required]
    public function setOwnStores(OwnStores $ownStores): void
    {
        $this->ownStores = $ownStores;
    }

    /** What the list keeps of the records: those whose store is one of these. */
    protected function ofStores(array $ids): Criterion|Group
    {
        return Criterion::of('order.store.id', $ids);
    }

    /** @return list<int|string>|null null: every store's */
    protected function ownStoreIds(): ?array
    {
        return MarketplaceVoter::VIEW === $this->getEntityPermission() ? $this->ownStores->ids() : null;
    }

    /** Every page and action of a record finds it here. */
    protected function findEntity(string $entityId): object
    {
        $record = parent::findEntity($entityId);
        if (null !== $this->ownStoreIds() && !$this->isGranted(MarketplaceVoter::PRICING, $record)) {
            throw $this->createAccessDeniedException('This record is another store\'s.');
        }

        return $record;
    }

    protected function indexCriteria(Crud $crud, string $query, Filters $filters, array $filterValues): array
    {
        $criteria = parent::indexCriteria($crud, $query, $filters, $filterValues);
        if (null !== $ids = $this->ownStoreIds()) {
            $criteria[] = Group::of(Parser::SEPARATOR_AND, $this->ofStores($ids));
        }

        return $criteria;
    }
}
