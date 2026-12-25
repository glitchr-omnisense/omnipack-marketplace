<?php

namespace Base\Marketplace\Invoice;

use Omnistate\Identifier\VatNumber;

/**
 * What a seller's identity still lacks to be written on an invoice, where it
 * is frozen: a name and an address, a VAT number where VAT is charged - or
 * owed by the buyer, or exempt because it is exported -, and nothing that is
 * visibly a blank left for later ("[VAT number to supply]", "à compléter").
 *
 * @internal
 */
final class SellerIdentity
{
    private const BLANK = '/\[[^\]]*\]|à (compléter|fournir|renseigner)|\bto (supply|complete|fill in)\b|\b(TODO|TBD)\b/iu';

    /**
     * @param array<string, mixed> $seller as InvoiceComposer::sellerFor() gives it
     * @param array<string, mixed> $totals the invoice's
     *
     * @return array<string, string> the fields to supply (marketplace.invoice.seller's names) => what is there in their place
     */
    public static function missing(array $seller, array $totals): array
    {
        $missing = [];
        foreach ($seller as $field => $value) {
            $value = implode(', ', array_filter((array) $value, 'is_scalar'));
            if ('store' !== $field && preg_match(self::BLANK, $value)) {
                $missing[$field] = $value;
            }
        }
        foreach (['name', 'street', 'city'] as $field) {
            if ([] === array_filter((array) ($seller[$field] ?? []), static fn (mixed $value) => '' !== trim((string) $value))) {
                $missing[$field] = '';
            }
        }
        $number = trim((string) ($seller['vat_number'] ?? ''));
        // Without VAT under its own regime (France: article 293 B du CGI), a seller may have no number.
        $required = ($totals['vat'] ?? 0) > 0 || \in_array($totals['exemption']['category'] ?? null, ['AE', 'G'], true);
        if ('' === $number ? $required : !self::isVatNumber($number)) {
            $missing['vat_number'] = $number;
        }

        return $missing;
    }

    /** Written as its member state writes them - its key is not judged here -; another country's: digits enough. */
    private static function isVatNumber(string $number): bool
    {
        if (null !== VatNumber::normalize($number)) {
            return true;
        }

        return !isset(VatNumber::FORMATS[strtoupper(substr($number, 0, 2))]) && preg_match('/^[A-Z]{0,3}[ .\-]?[\dA-Z][\dA-Z .\-\/]{5,24}$/i', $number) && preg_match_all('/\d/', $number) >= 5;
    }
}
