<?php

namespace Base\Marketplace\Service;

use Base\Contract\UnitOfWork;
use Base\Database\Repository\Finder\Criterion;
use Base\Database\Repository\Finder\Group;
use Base\Database\Repository\Finder\Key;
use Base\Database\Repository\Finder\Parser;
use Base\Database\UnitOfWorks;
use Base\Marketplace\Entity\Order;
use Base\Marketplace\Entity\Order\Address\BillingAddress;

/**
 * The address an order is invoiced to, asked at the checkout where no
 * delivery address is: an order made from a quote goes where its quote says
 * - in the client's own words, or nowhere for a fitting in the workshop -,
 * and its invoice needs a street, a postcode and a city all the same.
 *
 * @internal
 */
final class Billing
{
    /** What an invoice cannot do without. */
    private const REQUIRED = ['name', 'street', 'zip', 'city', 'country'];

    public function __construct(private readonly UnitOfWork $unitOfWork)
    {
    }

    public function isAsked(Order $order): bool
    {
        return $order->isQuoted();
    }

    /**
     * The address known already, as the form's values: the order's, the one
     * written on its quote, else the last one this customer was invoiced to.
     *
     * @return array<string, string>
     */
    public function addressOf(Order $order): array
    {
        $delivery = $order->getShippingAddress();
        $address = $order->getBillingAddress() ?? ('' !== trim((string) $delivery?->getStreetAddress()) ? $delivery : null) ?? $this->last($order);

        return [
            'name' => (string) ($order->getBillingAddress()?->getName() ?? $delivery?->getName() ?? $address?->getName()),
            'street' => (string) $address?->getStreetAddress(),
            'additional' => (string) $address?->getAffix(),
            'zip' => (string) $address?->getZipCode(),
            'city' => (string) $address?->getCity(),
            'country' => (string) ($address?->getCountry() ?: 'FR'),
        ];
    }

    /**
     * Puts it on the order.
     *
     * @param array<string, mixed> $fields as addressOf() names them
     *
     * @return string|null the key of what is wrong (billing.error.*), or null when it is set
     */
    public function apply(Order $order, array $fields): ?string
    {
        $fields = self::typed($fields);
        foreach (self::REQUIRED as $required) {
            if ('' === $fields[$required]) {
                return 'billing.error.address';
            }
        }
        if (!preg_match('/^[A-Za-z]{2}$/', $fields['country'])) {
            return 'shipping.error.country';
        }

        $address = $order->getBillingAddress() ?? new BillingAddress($fields['name']);
        $address->setName($fields['name']);
        $address->setStreetAddress($fields['street']);
        $address->setAffix($fields['additional'] ?: null);
        $address->setZipCode($fields['zip']);
        $address->setCity($fields['city']);
        $address->setCountry(strtoupper($fields['country']));
        $address->setUser($order->getCustomer());
        $address->setOrder($order);
        $this->unitOfWork->persist($address);

        return null;
    }

    /**
     * What was typed, to print again or to keep: every field, no other, none longer than its column.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, string>
     */
    public static function typed(array $fields): array
    {
        $typed = [];
        foreach ([...self::REQUIRED, 'additional'] as $name) {
            $typed[$name] = \is_scalar($fields[$name] ?? null) ? mb_substr(trim((string) $fields[$name]), 0, 255) : '';
        }

        return $typed;
    }

    private function last(Order $order): ?BillingAddress
    {
        $customer = $order->getCustomer();
        $last = null === $customer ? null : UnitOfWorks::repositories($this->unitOfWork)->of(Order::class)->findOneBy([
            'customer' => Key::of($customer),
            Group::of(Parser::SEPARATOR_AND, Criterion::of('billingAddress', Key::of(null), Parser::OPTION_NOT_EQUAL)),
        ], ['id' => 'DESC']);

        return $last?->getBillingAddress();
    }
}
