<?php

namespace Tests\Base\Marketplace\Invoice;

use Base\Marketplace\Invoice\InvoiceComposer;
use Base\Marketplace\Invoice\SellerIdentity;
use Base\Marketplace\Pricing\ExportExemption;
use Base\Marketplace\Pricing\ReverseCharge;
use Base\Marketplace\Pricing\StoreVatRegime;
use PHPUnit\Framework\TestCase;

/** What an invoice is refused for want of. */
final class SellerIdentityTest extends TestCase
{
    private const SELLER = ['name' => 'Atelier Martin', 'street' => ['12 rue des Tanneurs'], 'postcode' => '67000', 'city' => 'Strasbourg', 'country' => 'FR', 'vat_number' => 'FR40123456789', 'store' => 'Atelier'];

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}> the seller, the totals, the fields missing */
    public static function sellers(): iterable
    {
        $taxed = ['vat' => 2000, 'exemption' => null];
        yield 'complete' => [[], $taxed, []];
        yield 'no VAT number, VAT charged' => [['vat_number' => null], $taxed, ['vat_number']];
        yield 'an empty VAT number' => [['vat_number' => ' '], $taxed, ['vat_number']];
        yield 'a blank left for later' => [['vat_number' => '[N° TVA intracommunautaire à fournir]'], $taxed, ['vat_number']];
        yield 'words in its place' => [['vat_number' => 'à compléter'], $taxed, ['vat_number']];
        yield 'a French one too short' => [['vat_number' => 'FR40 1234'], $taxed, ['vat_number']];
        yield 'spaced as people write it' => [['vat_number' => 'FR 40 123 456 789'], $taxed, []];
        yield 'the SIREN' => [['vat_number' => '732829320'], $taxed, []];
        yield 'a German one' => [['vat_number' => 'DE 123456789', 'country' => 'DE'], $taxed, []];
        yield 'a Swiss one' => [['vat_number' => 'CHE-123.456.789', 'country' => 'CH'], $taxed, []];
        yield 'a Japanese one' => [['vat_number' => 'T1234567890123', 'country' => 'JP'], $taxed, []];
        yield 'a British one' => [['vat_number' => 'GB123456789', 'country' => 'GB'], $taxed, []];
        yield 'under the franchise, none' => [['vat_number' => null], ['vat' => 0, 'exemption' => InvoiceComposer::exemption(StoreVatRegime::MENTION)], []];
        yield 'under the franchise, a blank' => [['vat_number' => '[à fournir]'], ['vat' => 0, 'exemption' => InvoiceComposer::exemption(StoreVatRegime::MENTION)], ['vat_number']];
        yield 'reverse charge' => [['vat_number' => null], ['vat' => 0, 'exemption' => InvoiceComposer::exemption(ReverseCharge::MENTION)], ['vat_number']];
        yield 'export' => [['vat_number' => null], ['vat' => 0, 'exemption' => InvoiceComposer::exemption(ExportExemption::MENTION)], ['vat_number']];
        yield 'nothing taxed, nothing said' => [['vat_number' => null], ['vat' => 0, 'exemption' => null], []];
        yield 'no address' => [['street' => [], 'city' => ''], $taxed, ['street', 'city']];
        yield 'an address left for later' => [['street' => ['[Adresse à fournir]']], $taxed, ['street']];
        yield 'no postcode, as in some countries' => [['postcode' => ''], $taxed, []];
        yield 'a SIRET left for later' => [['siret' => '[SIRET]'], $taxed, ['siret']];
        yield 'names that only look like blanks' => [['name' => 'Todo Vino SL', 'street' => ['Rua Todo o Mundo 3', '[Bâtiment B] 2e étage']], $taxed, []];
        yield 'a name with brackets' => [['name' => 'Studio [plan B]'], $taxed, []];
        yield 'a name to supply' => [['name' => 'TODO: legal name'], $taxed, ['name']];
        yield 'a second address line to supply' => [['street' => ['12 rue des Tanneurs', 'Bâtiment à compléter']], $taxed, ['street']];
        yield 'a street in English to supply' => [['street' => ['Street to fill in']], $taxed, ['street']];
        yield 'a town that is its country' => [['city' => '', 'country' => 'SG'], $taxed, []];
        yield 'a town missing elsewhere' => [['city' => ''], $taxed, ['city']];
        $untaxed = ['vat' => 0, 'exemption' => null];
        yield 'the franchise, in words' => [['vat_number' => 'TVA non applicable, art. 293 B du CGI'], $untaxed, []];
        yield 'none, said so' => [['vat_number' => 'N/A'], ['vat' => 0, 'exemption' => InvoiceComposer::exemption(StoreVatRegime::MENTION)], []];
        yield 'words where VAT is charged' => [['vat_number' => 'TVA non applicable, art. 293 B du CGI'], $taxed, ['vat_number']];
        yield 'a number mistyped, no VAT charged' => [['vat_number' => 'FR40 12345678'], $untaxed, ['vat_number']];
    }

    /**
     * @dataProvider sellers
     *
     * @param array<string, mixed> $seller
     * @param array<string, mixed> $totals
     * @param list<string>         $missing
     */
    public function testWhatIsMissing(array $seller, array $totals, array $missing): void
    {
        self::assertSame($missing, array_keys(SellerIdentity::missing($seller + self::SELLER, $totals)));
    }

    /** What stands in a VAT number's place is not printed, or sent to a platform, as one. */
    public function testWordsAreNoVatNumber(): void
    {
        $untaxed = ['vat' => 0, 'exemption' => null];
        $franchise = ['vat' => 0, 'exemption' => InvoiceComposer::exemption(StoreVatRegime::MENTION)];
        $said = 'TVA non applicable, art. 293 B du CGI';

        [$seller, $words] = SellerIdentity::withoutWords(['vat_number' => $said] + self::SELLER, $untaxed);
        self::assertNull($seller['vat_number']);
        self::assertSame('Atelier Martin', $seller['name']);
        self::assertSame($said, $words, 'a mention of the invoice');

        [$seller, $words] = SellerIdentity::withoutWords(['vat_number' => $said] + self::SELLER, $franchise);
        self::assertNull($seller['vat_number']);
        self::assertNull($words, 'the invoice says it already');

        [$seller, $words] = SellerIdentity::withoutWords(['vat_number' => 'N/A'] + self::SELLER, $untaxed);
        self::assertNull($seller['vat_number']);
        self::assertNull($words, 'which says nothing');

        self::assertSame([self::SELLER, null], SellerIdentity::withoutWords(self::SELLER, $untaxed), 'a number stays');
    }
}
