<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The teacher's comparison of a transmission of the e-reporting (lot 6, step 6.3i, pure; as the CA3's at 3.2): what
 * the student filed against what the dossier's documents give, line by line - B2C by day, category and rate or by
 * day of receipt and rate, international invoice by invoice (and day of receipt for a payment) -, in the order of
 * the documents' reading, the lines filed that the documents no longer give after them. It shows; the teacher
 * decides.
 */
final class EReportingComparison
{
    /** @return list<EReportingComparisonRow> */
    public static function of(EReportingContent $filed, EReportingContent $expected): array
    {
        return [
            ...self::pair('B2C', self::b2c($filed), self::b2c($expected)),
            ...self::pair('International', self::international($filed), self::international($expected)),
            ...self::pair('B2C', self::b2cPayments($filed), self::b2cPayments($expected)),
            ...self::pair('International', self::internationalPayments($filed), self::internationalPayments($expected)),
        ];
    }

    /**
     * @param array<string, array{string, ?string, Money, ?Money}> $filed    key => [label, category, first, second]
     * @param array<string, array{string, ?string, Money, ?Money}> $expected
     *
     * @return list<EReportingComparisonRow>
     */
    private static function pair(string $section, array $filed, array $expected): array
    {
        $rows = [];
        foreach ($expected as $key => [$label, $category, $first, $second]) {
            $mine = $filed[$key] ?? null;
            $rows[] = new EReportingComparisonRow($section, $label, $mine[1] ?? null, $category, $mine[2] ?? null, $first, $mine[3] ?? null, $second);
        }
        foreach ($filed as $key => [$label, $category, $first, $second]) {
            if (!isset($expected[$key])) {
                $rows[] = new EReportingComparisonRow($section, $label, $category, null, $first, null, $second, null);
            }
        }

        return $rows;
    }

    /** @return array<string, array{string, ?string, Money, ?Money}> */
    private static function b2c(EReportingContent $content): array
    {
        $lines = [];
        foreach ($content->b2c as $line) {
            $lines[$line->day->format('Y-m-d').'|'.$line->category.'|'.$line->rate] = [\sprintf('%s · %s', FrenchFormat::date($line->day), self::rate($line->rate)), $line->category, $line->base, $line->vat];
        }

        return $lines;
    }

    /** @return array<string, array{string, ?string, Money, ?Money}> */
    private static function international(EReportingContent $content): array
    {
        $lines = [];
        foreach ($content->international as $line) {
            $lines[$line->direction.'|'.$line->number] = [\sprintf('%s %s · %s', EReportingInternationalLine::PURCHASE === $line->direction ? 'Achat' : 'Vente', $line->number, $line->party), $line->category, $line->base(), $line->vat()];
        }

        return $lines;
    }

    /** @return array<string, array{string, ?string, Money, ?Money}> */
    private static function b2cPayments(EReportingContent $content): array
    {
        $lines = [];
        foreach ($content->b2cPayments as $line) {
            $lines[$line->day->format('Y-m-d').'|'.$line->rate] = [\sprintf('Encaissé le %s · %s', FrenchFormat::date($line->day), self::rate($line->rate)), null, $line->amount, null];
        }

        return $lines;
    }

    /** @return array<string, array{string, ?string, Money, ?Money}> */
    private static function internationalPayments(EReportingContent $content): array
    {
        $lines = [];
        foreach ($content->internationalPayments as $line) {
            foreach ($line->byRate as $rate => $amount) {
                $lines[$line->key().'|'.$rate] = [\sprintf('%s · %s, encaissé le %s · %s', $line->number, $line->party, FrenchFormat::date($line->paidOn), self::rate((string) $rate)), null, $amount, null];
            }
        }

        return $lines;
    }

    private static function rate(string $rate): string
    {
        return str_replace('.', ',', $rate).' %';
    }
}
