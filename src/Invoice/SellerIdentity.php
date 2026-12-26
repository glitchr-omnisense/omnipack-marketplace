<?php

namespace Base\Marketplace\Invoice;

use Omnistate\Identifier\VatNumber;

/**
 * What a seller's identity still lacks to be written on an invoice, where it
 * is frozen: a name and an address, a VAT number where VAT is charged - or
 * owed by the buyer, or exempt because it is exported -, and nothing that is
 * visibly a blank left for later ("[VAT number to supply]", "à compléter").
 * A shop may be called "Todo Vino" or "Studio [plan B]": what looks like a
 * blank is one when it is all there is.
 *
 * @internal
 */
final class SellerIdentity
{
    private const BLANKS = [
        '/^\s*\[[^\]]*\]\s*$/u',
        '/^\s*(TODO|TBD)\s*(:.*)?$/u',
        '/^\s*à (compléter|fournir|renseigner)\b|(^|\s)à (compléter|fournir|renseigner)\W*$/iu',
        '/^\s*[Tt]o (supply|complete|fill in)\b|\sto (supply|complete|fill in)\W*$/u',
    ];

    /** Countries that are one town: their addresses may name none. */
    private const WITHOUT_CITY = ['GI', 'HK', 'MC', 'MO', 'SG', 'VA'];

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
            foreach (array_filter((array) $value, 'is_scalar') as $line) {
                if ('store' !== $field && self::isBlank((string) $line)) {
                    $missing[$field] = (string) $line;
                }
            }
        }
        $required = ['name', 'street', 'city'];
        if (\in_array(strtoupper(trim((string) ($seller['country'] ?? ''))), self::WITHOUT_CITY, true)) {
            $required = ['name', 'street'];
        }
        foreach ($required as $field) {
            if ([] === array_filter((array) ($seller[$field] ?? []), static fn (mixed $value) => '' !== trim((string) $value))) {
                $missing[$field] = '';
            }
        }
        $number = trim((string) ($seller['vat_number'] ?? ''));
        if ('' === $number ? self::needsVatNumber($totals) : !self::isVatNumber($number) && !self::isWords($number, $totals)) {
            $missing['vat_number'] = $number;
        }

        return $missing;
    }

    /**
     * The seller as an invoice without VAT writes it: "N/A" or "TVA non applicable, art. 293 B du CGI" in place of a VAT
     * number is no number, on the page or in the Factur-X. What it says is given back, to be a mention.
     *
     * @param array<string, mixed> $seller
     * @param array<string, mixed> $totals
     *
     * @return array{array<string, mixed>, ?string} the seller, and the words worth a mention
     */
    public static function withoutWords(array $seller, array $totals): array
    {
        $words = trim((string) ($seller['vat_number'] ?? ''));
        if ('' === $words || self::isVatNumber($words) || self::isBlank($words) || !self::isWords($words, $totals)) {
            return [$seller, null];
        }

        // Two words or more say something; the invoice may state its exemption already.
        return [['vat_number' => null] + $seller, preg_match('/\p{L}{2,}\s+\p{L}{2,}/u', $words) && null === ($totals['exemption']['reason'] ?? null) ? $words : null];
    }

    private static function isBlank(string $value): bool
    {
        foreach (self::BLANKS as $blank) {
            if (preg_match($blank, $value)) {
                return true;
            }
        }

        return false;
    }

    /** Without VAT under its own regime (France: article 293 B du CGI), a seller may have no number. */
    private static function needsVatNumber(array $totals): bool
    {
        return ($totals['vat'] ?? 0) > 0 || \in_array($totals['exemption']['category'] ?? null, ['AE', 'G'], true);
    }

    /** Words where no number is needed - not a number mistyped, which has its digits. */
    private static function isWords(string $value, array $totals): bool
    {
        return !self::needsVatNumber($totals) && preg_match_all('/\d/', $value) < 5;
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
