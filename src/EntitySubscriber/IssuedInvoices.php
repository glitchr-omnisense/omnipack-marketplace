<?php

namespace Base\Marketplace\EntitySubscriber;

use Base\Contract\Lifecycle\PreUpdate;
use Base\Marketplace\Entity\Invoice;

/**
 * An issued invoice changes its state only (Invoice::MUTABLE): any other update is refused before it is written. A
 * listener of omnibase's neutral lifecycle (an invokable of an EntitySubscriber folder, tagged by omnibridge/symfony's
 * LifecycleListenersPass): the same on every persistence - omnibridge/doctrine relays Doctrine's preUpdate to it,
 * omnibridge/eloquent dispatches its own.
 */
final class IssuedInvoices
{
    public function __invoke(object $event): void
    {
        if ($event instanceof PreUpdate && $event->entity instanceof Invoice) {
            $event->entity->refuseChanges(array_keys($event->changes()));
        }
    }
}
