<?php

namespace Base\Marketplace\Service;

use Base\Contract\UnitOfWork;
use Base\Database\UnitOfWorks;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Sales\Region;
use Base\Marketplace\Pricing\ExportExemption;

/**
 * The VAT rates a quote's lines will be charged once accepted, for its seller to read before: a free line has its
 * store's, which may have none when the rates are only on the products.
 *
 * @internal
 */
class QuoteVat
{
    public function __construct(
        private readonly UnitOfWork $unitOfWork,
        private readonly Pricing $pricing,
        private readonly QuoteToOrder $orders,
    ) {
    }

    /**
     * Each line's rate, in its order (0.2 for 20 %), and whether no VAT is what the sale wants: a store that charges
     * none, an export. Null when no store sells it yet. A buyer who owes the VAT themself is known when they accept.
     *
     * @return array{rates: list<float>, exempt: bool}|null
     */
    public function of(Quote $quote): ?array
    {
        try {
            $store = $this->orders->storeOf($quote);
        } catch (\LogicException) {
            return null;
        }
        $exempt = !$store->chargesVat() || (null !== $quote->getCountry() && '' !== $quote->getCountry() && !ExportExemption::inEu($quote->getCountry()));
        // The region its order will have (RegionResolver), not made here.
        $region = $store->getRegions()->first() ?: UnitOfWorks::repositories($this->unitOfWork)->of(Region::class)->findOneBy(['slug' => 'marketplace-'.strtolower($store->getCurrency() ?: $quote->getCurrency())]);
        $order = new Order($store); // never saved: only asked whose store it is
        $rates = [];
        foreach ($quote->getLines() as $line) {
            $rates[] = $exempt ? 0.0 : $this->pricing->vatRateFor($line->getProduct() ?? new Product(), $region, $order);
        }

        return ['rates' => $rates, 'exempt' => $exempt];
    }

    /** @return list<string> the lines sold without VAT by a store that charges it: worth a look before sending */
    public function untaxed(Quote $quote): array
    {
        $vat = $this->of($quote);
        $labels = [];
        foreach (null === $vat || $vat['exempt'] ? [] : array_values($quote->getLines()->toArray()) as $i => $line) {
            if (0.0 === $vat['rates'][$i] && $line->getAmount() > 0) {
                $labels[] = (string) $line;
            }
        }

        return $labels;
    }
}
