<?php

namespace Base\Marketplace\Service;

use Base\Entity\User;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Address\ShippingAddress;
use Base\Marketplace\Entity\Order\OrderItem;
use Base\Marketplace\Entity\Product;
use Base\Marketplace\Entity\Quote;
use Base\Marketplace\Entity\Quote\AbstractQuote;
use Base\Marketplace\Entity\Quote\QuoteLine;
use Base\Marketplace\Entity\Store;
use Base\Marketplace\Enum\OrderState;
use Base\Marketplace\Enum\QuoteStatus;
use Base\Database\Repository\ServiceEntityRepository;
use Base\Database\UnitOfWorks;
use Base\Contract\UnitOfWork;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The client accepts a quote: it becomes an order of its own, at the
 * quote's prices - each line a product of the catalogue (or a one-off
 * product for a free line), its lots counted in units, the quote's
 * discount in each price - delivered where the quote says (an export's
 * order carries no VAT: Pricing\ExportExemption), waiting in the client's
 * carts to be paid like any other (a transfer, a card).
 *
 * omnibase/forge extends it: a studio's quote becomes one HourPack.
 */
class QuoteToOrder
{
    public function __construct(
        protected readonly UnitOfWork $unitOfWork,
        protected readonly ?Pricing $pricing = null,
        protected readonly ?RegionResolver $regions = null,
        #[Autowire('%marketplace.quotes.store%')] protected readonly ?string $storeSlug = null,
    ) {
    }

    protected function unitOfWork(): UnitOfWork
    {
        return $this->unitOfWork;
    }

    /** @throws \DomainException quote.error.not_acceptable */
    public function accept(AbstractQuote $quote, User $client): Order
    {
        if (!$quote instanceof Quote) {
            throw new \LogicException(sprintf('%s has no order of its own: its bundle turns it into one.', $quote::class));
        }
        // Sent and still valid - or accepted already and not paid yet: back
        // to its order it goes.
        if (!$quote->isAcceptable() && !QuoteStatusGuard::isAwaitingPayment($quote)) {
            throw new \DomainException('quote.error.not_acceptable');
        }

        // The quote's row locked and read again: a double click (or two
        // tabs) made two orders, the client paid twice.
        $order = $this->unitOfWork()->transactional(function () use ($quote, $client): Order {
            if (null !== $quote->getId()) {
                // Its row locked and read again (SELECT ... FOR UPDATE).
                $quotes = UnitOfWorks::repositories($this->unitOfWork())->of($quote::class);
                \assert($quotes instanceof ServiceEntityRepository);
                $quotes->lockOneBy(['id' => $quote->getId()]);
            }
            // Its order again when one waits for its money; else a new one.
            $order = $quote->getOrder();
            $waiting = $order && !$order->isPaid() && (OrderState::CART === $order->getState() || $order->isPending());
            if (!$waiting) {
                $order = $this->orderOf($quote, $client);
                $quote->setOrder($order);
            }
            if (QuoteStatus::ACCEPTED !== $quote->getStatus()) {
                $quote->setClient($quote->getClient() ?? $client);
                $quote->accept();
            }

            return $order;
        });

        return $order;
    }

    /** The store the order is made in: the quote's, its first product's, else marketplace.quotes.store. */
    public function storeOf(Quote $quote): Store
    {
        if ($quote->getStore()) {
            return $quote->getStore();
        }
        foreach ($quote->getLines() as $line) {
            if ($store = $line->getProduct()?->getStore()) {
                return $store;
            }
        }
        $store = $this->storeSlug ? UnitOfWorks::repositories($this->unitOfWork())->of(Store::class)->findOneBy(['slug' => $this->storeSlug]) : null;

        return $store ?? throw new \LogicException('A quote needs a store for its order: set it on the quote, or marketplace.quotes.store.');
    }

    /** The order's lines: [product, quantity, unit price after the discount, comment] - pure, for the tests and the page. */
    public function itemsOf(Quote $quote): array
    {
        $items = [];
        $keep = 100 - $quote->getDiscountPercent();
        foreach ($quote->getLines() as $line) {
            // By the unit when a lot's price shares out to the cent, else by the lot.
            $byUnit = 0 === $line->getLotPrice() % $line->getLotSize();
            $quantity = $byUnit ? $line->getUnits() : $line->getQuantity();
            $unit = $byUnit ? intdiv($line->getLotPrice(), $line->getLotSize()) : $line->getLotPrice();
            $comment = $line->getLotSize() > 1 ? sprintf('%d × %d', $line->getQuantity(), $line->getLotSize()) : null;
            $items[] = [$line, $quantity, (int) round($unit * $keep / 100), $comment];
        }

        return $items;
    }

    protected function orderOf(Quote $quote, User $client): Order
    {
        $store = $this->storeOf($quote);
        $order = new Order($store);
        $order->setCustomer($client);
        if ($this->regions) {
            $order->setRegion($this->regions->for($store));
        }
        $order->setCurrency($quote->getCurrency());
        $order->setQuoteReference($quote->getReference());
        $this->unitOfWork()->persist($order);

        // The quote's discount shared between its lines, to the cent: a price after it rounded unit by unit,
        // times a hundred units, is another total than the one the client accepted.
        $before = $taken = 0;
        foreach ($this->itemsOf($quote) as [$line, $quantity, $unitPrice, $comment]) {
            $product = $line->getProduct() ?? $this->oneOff($line, $quote);
            $item = new OrderItem($product, $quantity);
            $item->setCurrency($quote->getCurrency());
            $item->setUnitPrice($unitPrice, $quote->getCurrency());
            if ($quote->getDiscountPercent() > 0) {
                $before += $line->getAmount();
                $share = (int) round($quote->getDiscountAmount() * $before / max(1, $quote->getSubtotal())) - $taken;
                $taken += $share;
                $item->setUnitPrice(intdiv($line->getAmount(), $quantity), $quote->getCurrency());
                $item->setDiscountCharge($share, $quote->getCurrency());
            }
            $item->setComment(trim($line->getLabel().($comment ? ' ('.$comment.')' : '')));
            $order->addItem($item);
            $this->unitOfWork()->persist($item);
        }

        $address = new ShippingAddress($quote->getCompanyName() ?? $quote->getContactName());
        [$street, $affix, $zipCode, $city] = $this->deliveryOf($quote);
        $address->setStreetAddress($street);
        $address->setAffix($affix);
        $address->setZipCode($zipCode);
        $address->setCity($city);
        $address->setCountry($quote->getCountry() ?? 'FR');
        $address->setOrder($order);
        $order->setShippingAddress($address);
        $this->unitOfWork()->persist($address);

        $this->unitOfWork()->flush();
        $this->pricing?->reprice($order);

        return $order;
    }

    /**
     * Where it goes, read in the lines the client typed: from the last one up, the postcode and the city ("67000
     * Strasbourg", or "12 rue des Tonneliers, 67000 Strasbourg" on one line); the first of the others is the street,
     * the rest what completes it, none left out. The first line often says for whom: the name the parcel is already
     * addressed to is not repeated, the contact's of a company completes the address. All empty when the quote names no address: a fitting at the
     * workshop goes nowhere, its order's address only says the country.
     *
     * @return array{string, ?string, string, string}
     */
    private function deliveryOf(Quote $quote): array
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $quote->getDeliveryAddress())), static fn (string $line): bool => '' !== $line));
        $zipCode = $city = '';
        foreach (array_reverse(array_keys($lines)) as $i) {
            if ($town = $this->townIn($lines[$i], $quote->getCountry())) {
                [$before, $zipCode, $city, $after] = $town;
                array_splice($lines, $i, 1, array_filter([$before, $after], static fn (string $part): bool => '' !== $part));
                break;
            }
        }
        $same = static fn (?string $name): bool => null !== $name && '' !== trim($name) && mb_strtolower(trim($name)) === mb_strtolower($lines[0] ?? '');
        if ($same($quote->getCompanyName() ?? $quote->getContactName())) {
            array_shift($lines);
        } elseif (\count($lines) > 1 && $same($quote->getContactName())) {
            $lines[] = array_shift($lines);
        }
        $place = (string) $quote->getPlace();
        $street = array_shift($lines) ?? $place;

        return [
            mb_substr($street, 0, 255),
            $lines ? mb_substr(implode(', ', $lines), 0, 255) : null,
            $zipCode,
            mb_substr('' !== $city ? $city : $place, 0, 255),
        ];
    }

    /**
     * The postcode and the city of a typed line, with what stands before and after them. Null when it has none: the
     * number before "route de Colmar" is the street's, the one after "BP" a post office box.
     *
     * @return array{string, string, string, string}|null what is before, the postcode, the city, what is after
     */
    private function townIn(string $line, ?string $country): ?array
    {
        $parts = preg_split('/\s*[,;]\s*/u', $line);
        for ($i = \count($parts) - 1; $i >= 0; --$i) {
            if (!preg_match('/^(?:(.*\S)\s+)?(?:([A-Z]{1,3})-)?(\d{4,5})\s+(\D.*)$/u', $parts[$i], $found)) {
                continue;
            }
            [, $before, $abroad, $zipCode, $city] = $found;
            if (preg_match('/^(?!BP|CS|TSA)[A-Z]{1,3}$/', $before)) {
                [$before, $abroad] = ['', $before];
            }
            // Four digits are a postcode at the start of a line, and in another country than France.
            $number = 4 === \strlen($zipCode) && '' === $abroad && ('' !== $before || 'FR' === $country);
            if ($number || preg_match('/\b(?:BP|CS|TSA)$/', $before) || $this->isStreet($city)) {
                continue;
            }

            return [
                implode(', ', array_filter([...\array_slice($parts, 0, $i), $before], static fn (string $part): bool => '' !== $part)),
                $zipCode,
                $city,
                implode(', ', \array_slice($parts, $i + 1)),
            ];
        }

        return null;
    }

    /** Whether what follows a number is a street's name: "route de Colmar", "bis rue Haute", "Main Street". "Rue" alone is a town. */
    private function isStreet(string $words): bool
    {
        return 1 === preg_match('/^(?:(?:bis|ter|quater|[a-d])\s+)?(?:rue|route|rte|chemin|avenue|ave?\.?|boulevard|bld|bd|allées?|impasse|quai|place|square|passage|sentier|montée|faubourg|chaussée|esplanade|promenade|rond-point|ruelle|voie|lotissement|hameau|lieu-dit|résidence|cours\s+(?:de|du|des))\s+\S/iu', $words)
            || 1 === preg_match('/\s(?:street|road|avenue|lane|drive|boulevard|stra(?:ß|ss)e)$/iu', $words);
    }

    /** A free line (the transport, a label): a product of its own, in no store, never listed. */
    protected function oneOff(QuoteLine $line, Quote $quote): Product
    {
        $product = new Product(null, null, $line->getLotPrice(), $quote->getCurrency());
        $product->setTitle($line->getLabel() ?: $quote->getReference());
        $product->setSlug(strtolower($quote->getReference()).'-'.substr(hash('crc32b', $quote->getToken().$line->getPosition()), 0, 6));
        $this->unitOfWork()->persist($product);

        return $product;
    }
}
