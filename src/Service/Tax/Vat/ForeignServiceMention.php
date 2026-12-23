<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * Why an invoice of services to a business established outside France bears no VAT (step 9C.4, pure):
 * the sentence its paper prints (CGI annexe II art. 242 nonies A: the reference of the provision, and
 * « autoliquidation » when the customer accounts for the tax). Null for anything else: a sale in France,
 * to a private person, of goods, or with VAT. A service tied to a property abroad falls under art.
 * 259 A: nothing in the books says so, the sentence is the general rule's.
 */
final class ForeignServiceMention
{
    /**
     * @param list<array{account: string, rate: string}> $lines the revenue account and VAT rate of each line
     * @param list<string>                               $euCountries
     */
    public static function of(string $country, bool $individual, array $lines, array $euCountries): ?string
    {
        if ([] === $lines || $individual || \in_array($country, ['', 'FR', SaleNature::MONACO], true)) {
            return null;
        }
        if (\in_array(false, SaleNature::services(array_column($lines, 'account')), true) || array_any($lines, static fn (array $line): bool => 0.0 !== (float) $line['rate'])) {
            return null;
        }

        return \in_array($country, $euCountries, true)
            ? 'Autoliquidation par le preneur (art. 259-1 du CGI et art. 196 de la directive 2006/112/CE).'
            : 'TVA non applicable, art. 259-1 du CGI.';
    }
}
