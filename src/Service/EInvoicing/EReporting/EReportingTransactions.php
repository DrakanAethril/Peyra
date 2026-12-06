<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Document\VatLine;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The transactions a period transmits (lot 6, step 6.3h, pure; plan, donnees/facture-electronique/
 * e-reporting.yaml, `scope` and `transaction_data`), from the dossier's validated sales documents and posted
 * foreign purchase invoices:
 *
 * - **B2C**, a private customer's documents, aggregated by day, by category and by rate: TLB1 for goods, TPS1 for
 *   services, TNT1 for what bears no French VAT (a zero rate, the customer established abroad); a document « les
 *   deux » is split line by line by its articles' revenue accounts - a line that reads neither (port, a free line)
 *   follows the goods. A rate's base and VAT are the document's own, split between its categories in proportion
 *   to their lines: the base to the cent by the largest remainder, the VAT of each part but the largest computed
 *   on its base, the largest taking what is left - so the document's VAT is transmitted to the cent. A credit
 *   note counts in negative on its day.
 * - **B2B international**, a professional established outside France: each invoice, credit note (in negative) or
 *   deposit invoice, and each purchase invoice of a supplier established outside France, with its category (B
 *   becomes LB, S PS, M LBPS; for a purchase the preparation's choice, else the one proposed) and its bases and
 *   VAT by rate.
 * - a professional established in France is out of scope: its invoice goes through the platform.
 *
 * Every amount in euros, to the cent, each aggregate recomputable by hand.
 */
final class EReportingTransactions
{
    public const string GOODS = 'TLB1';
    public const string SERVICES = 'TPS1';
    public const string NOT_FRENCH = 'TNT1';

    private const array ORDER = [self::GOODS => 0, self::SERVICES => 1, self::NOT_FRENCH => 2];

    /**
     * @param list<EReportingSale>     $sales
     * @param list<EReportingPurchase> $purchases
     * @param array<string, string>    $chosen    a purchase's key => the category the preparation chose
     */
    public static function of(array $sales, array $purchases, array $chosen, string $siren, bool $debitsOption): EReportingContent
    {
        /** @var array<string, array{day: \DateTimeImmutable, category: string, rate: string, base: Money, vat: Money, sources: list<array{id: ?int, number: string}>}> $buckets */
        $buckets = [];
        $international = [];
        $outOfScope = [];
        foreach ($sales as $sale) {
            $sign = EReportingSale::CREDIT_NOTE === $sale->type ? -1 : 1;
            if ($sale->individual) {
                foreach (self::b2cParts($sale) as [$category, $rate, $base, $vat]) {
                    $key = $sale->date->format('Y-m-d').'|'.$category.'|'.$rate;
                    $bucket = $buckets[$key] ?? ['day' => $sale->date, 'category' => $category, 'rate' => $rate, 'base' => Money::zero(), 'vat' => Money::zero(), 'sources' => []];
                    $bucket['base'] = $bucket['base']->plus(Money::cents($sign * $base));
                    $bucket['vat'] = $bucket['vat']->plus(Money::cents($sign * $vat));
                    if (!\in_array($sale->number, array_column($bucket['sources'], 'number'), true)) {
                        $bucket['sources'][] = ['id' => $sale->id, 'number' => $sale->number];
                    }
                    $buckets[$key] = $bucket;
                }
            } elseif ($sale->isDomestic()) {
                $outOfScope[] = ['id' => $sale->id, 'number' => $sale->number, 'customer' => $sale->customer, 'date' => $sale->date];
            } else {
                $international[] = new EReportingInternationalLine(
                    EReportingInternationalLine::SALE,
                    $sale->id,
                    $sale->type,
                    $sale->number,
                    $sale->date,
                    $sale->customer,
                    $sale->country,
                    self::filled($sale->vatNumber),
                    match ($sale->category) {
                        'B' => 'LB',
                        'S' => 'PS',
                        'M' => 'LBPS',
                        default => null,
                    },
                    null,
                    null,
                    array_map(static fn (VatLine $line): VatLine => new VatLine(self::rateKey($line->rate), Money::cents($sign * $line->base->cents), Money::cents($sign * $line->vat->cents)), $sale->vatLines),
                );
            }
        }
        foreach ($purchases as $purchase) {
            $international[] = new EReportingInternationalLine(
                EReportingInternationalLine::PURCHASE,
                $purchase->id,
                'purchase_invoice',
                $purchase->number,
                $purchase->date,
                $purchase->supplier,
                $purchase->country,
                self::filled($purchase->vatNumber),
                $chosen[$purchase->key()] ?? $purchase->proposedCategory,
                $purchase->proposedCategory,
                $purchase->key(),
                array_map(static fn (VatLine $line): VatLine => new VatLine(self::rateKey($line->rate), $line->base, $line->vat), $purchase->vatLines),
            );
        }
        uasort($buckets, static fn (array $a, array $b): int => [$a['day'], self::ORDER[$a['category']] ?? 9] <=> [$b['day'], self::ORDER[$b['category']] ?? 9] ?: BigDecimal::of($b['rate'])->compareTo(BigDecimal::of($a['rate'])));
        usort($international, static fn (EReportingInternationalLine $a, EReportingInternationalLine $b): int => [$a->direction, $a->date, $a->number] <=> [$b->direction, $b->date, $b->number]);

        return new EReportingContent(
            $siren,
            $debitsOption,
            array_values(array_map(static fn (array $bucket): EReportingB2cLine => new EReportingB2cLine($bucket['day'], $bucket['category'], $bucket['rate'], $bucket['base'], $bucket['vat'], $bucket['sources']), $buckets)),
            $international,
            $outOfScope,
        );
    }

    /**
     * A private customer's document by category and rate, unsigned: [category, rate, base, VAT] in cents.
     *
     * @return list<array{string, string, int, int}>
     */
    public static function b2cParts(EReportingSale $sale): array
    {
        $fallback = self::fallbackLetter($sale);
        /** @var array<string, array<string, int>> $weights rate => category => net of its lines */
        $weights = [];
        foreach ($sale->lines as $line) {
            $rate = self::rateKey($line['rate']);
            $letter = match ($sale->category) {
                'B', 'S' => $sale->category,
                default => $line['letter'] ?? $fallback,
            };
            $category = self::category($letter, $rate, $sale->isDomestic());
            $weights[$rate][$category] = ($weights[$rate][$category] ?? 0) + $line['net'];
        }
        $parts = [];
        foreach ($sale->vatLines as $vatLine) {
            $rate = self::rateKey($vatLine->rate);
            $byCategory = $weights[$rate] ?? [self::category($fallback, $rate, $sale->isDomestic()) => 1];
            $categories = array_keys($byCategory);
            $bases = self::allocate($vatLine->base->cents, array_values($byCategory));
            $largest = array_search(max(array_map('abs', $bases)), array_map('abs', $bases), true);
            $vats = [];
            foreach ($bases as $index => $base) {
                $vats[$index] = $index === $largest ? 0 : self::vatOf($base, $rate);
            }
            $vats[$largest] = $vatLine->vat->cents - array_sum($vats);
            foreach ($categories as $index => $category) {
                $parts[] = [$category, $rate, $bases[$index], $vats[$index]];
            }
        }

        return $parts;
    }

    /** The VAT a base bears at a rate, rounded half up to the cent. */
    public static function vatOf(int $base, string $rate): int
    {
        return BigDecimal::of($base)->multipliedBy(BigDecimal::of($rate))->dividedBy(100, 0, RoundingMode::HalfUp)->toInt();
    }

    /** « 20 », « 5.5 », « 0 »: a rate written once, whatever its trailing zeros. */
    public static function rateKey(string $rate): string
    {
        return (string) BigDecimal::of($rate)->strippedOfTrailingZeros();
    }

    /**
     * Splits an amount in proportion to weights, to the cent: each share rounded down, the cents left to the
     * largest remainders (the first one on a tie). Zero weights only: the whole to the first.
     *
     * @param list<int> $weights
     *
     * @return list<int>
     */
    public static function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if (0 === $total || 1 === \count($weights)) {
            return array_map(static fn (int $index): int => 0 === $index ? $amount : 0, array_keys($weights));
        }
        $sign = $amount < 0 ? -1 : 1;
        $amount = abs($amount);
        $shares = [];
        $remainders = [];
        foreach ($weights as $index => $weight) {
            $exact = BigDecimal::of($amount)->multipliedBy($weight)->dividedBy($total, 6, RoundingMode::Down);
            $shares[$index] = $exact->toScale(0, RoundingMode::Down)->toInt();
            $remainders[$index] = $exact->minus($shares[$index]);
        }
        $left = $amount - array_sum($shares);
        uksort($remainders, static fn (int $a, int $b): int => $remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b);
        foreach (array_keys($remainders) as $index) {
            if ($left <= 0) {
                break;
            }
            ++$shares[$index];
            --$left;
        }
        ksort($shares);

        return array_values(array_map(static fn (int $share): int => $sign * $share, $shares));
    }

    private static function category(string $letter, string $rate, bool $domestic): string
    {
        if (!$domestic && BigDecimal::of($rate)->isZero()) {
            return self::NOT_FRENCH;
        }

        return 'S' === $letter ? self::SERVICES : self::GOODS;
    }

    /** What a line that reads neither goods nor services follows: the goods, but on a document of services alone. */
    private static function fallbackLetter(EReportingSale $sale): string
    {
        if ('S' === $sale->category) {
            return 'S';
        }
        if (null === $sale->category) {
            $letters = array_values(array_filter(array_column($sale->lines, 'letter')));
            if ([] !== $letters && [] === array_diff($letters, ['S'])) {
                return 'S';
            }
        }

        return 'B';
    }

    private static function filled(?string $value): ?string
    {
        return null === $value || '' === trim($value) ? null : trim($value);
    }
}
