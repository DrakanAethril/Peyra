<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The ratios of the financial analysis as a pure function (lot 5, step 5.4b), read on the statements of
 * one exercise and its analysis (management balances, functional balance sheet):
 *
 * - structure: coverage of the stable uses, indebtedness, repayment capacity;
 * - activité: change of the turnover (on the previous exercise), rate of value added, rate of gross
 *   operating margin;
 * - rentabilité: economic (operating result over the capital invested: stable uses + BFRE), financial
 *   (result over equity), commercial (result over turnover);
 * - rotation, in days of the period (30/360, `days`): storage of goods and of raw materials (average
 *   stock when the previous balance sheet is known), customer and supplier credit, including VAT at the
 *   normal rate (`vatRate`, a regulatory value; null: those two are not worked out).
 *
 * A ratio over the period is not annualised: on a part of the exercise, the profitability ratios read
 * the period's results.
 */
final class FinancialRatios
{
    public const array FAMILIES = ['structure' => 'Structure', 'activity' => 'Activité', 'profitability' => 'Rentabilité', 'rotation' => 'Rotation'];

    /** The posts of equity (« Capitaux propres », rubric I of the liabilities). */
    public const array EQUITY = ['DA', 'DB', 'DC', 'DD', 'DE', 'DF', 'DG', 'DH', 'DI', 'DJ', 'DK', 'DL'];

    /**
     * @param ?StatementFigures $before         the previous balance sheet (average stocks), null when unknown
     * @param ?Money            $turnoverBefore the previous exercise's turnover, null when unknown
     *
     * @return list<Ratio>
     */
    public static function compute(StatementFigures $figures, FunctionalResult $functional, Money $caf, Retreatments $retreatments, ?StatementFigures $before, ?Money $turnoverBefore, ?BigDecimal $vatRate, int $days): array
    {
        $turnover = $figures->lines('RA', 'RB');
        $stableUses = $functional->total(FunctionalMass::StableUses);
        $debts = $functional->total(FunctionalMass::FinancialDebts);
        $equity = $figures->gross(...self::EQUITY);
        $result = $figures->balance('RN');
        $invested = $stableUses->plus($functional->operatingRequirement());
        $ttc = null === $vatRate ? null : BigRational::of(100)->plus($vatRate)->dividedBy(100);
        // The average stock is never rounded: (initial + final) over twice the cost, times the days.
        $stock = static fn (string $post): Money => null === $before ? $figures->gross($post) : $figures->gross($post)->plus($before->gross($post));
        $stockDays = null === $before ? BigRational::of($days) : BigRational::of($days)->dividedBy(2);
        $stockWord = null === $before ? 'stock final' : 'stock moyen (initial + final) / 2';
        $purchases = $figures->lines('SA', 'SC', 'SE');
        $period = 'jours de la période ('.$days.')';

        return [
            new Ratio('coverage', 'structure', 'Financement des emplois stables', AnalysisRounding::ratio($functional->stableResources(), $stableUses), 'fois', 'ressources stables / emplois stables (≥ 1 : le FRNG est positif)'),
            new Ratio('indebtedness', 'structure', 'Endettement', AnalysisRounding::ratio($debts, $functional->total(FunctionalMass::OwnResources)), 'fois', 'dettes financières stables / ressources propres'),
            new Ratio('repayment', 'structure', 'Capacité de remboursement', AnalysisRounding::ratio($debts, $caf), 'années', 'dettes financières stables / CAF'),
            new Ratio('growth', 'activity', 'Variation du chiffre d’affaires', null === $turnoverBefore ? null : AnalysisRounding::ratio($turnover->minus($turnoverBefore), $turnoverBefore, 100), '%', '(CA N − CA N-1) / CA N-1 × 100'),
            new Ratio('value-added', 'activity', 'Taux de valeur ajoutée', AnalysisRounding::ratio($figures->balance('VAJ'), $turnover, 100), '%', 'valeur ajoutée / chiffre d’affaires HT × 100'),
            new Ratio('gross-margin', 'activity', 'Taux de marge brute d’exploitation', AnalysisRounding::ratio($figures->balance('EBE'), $turnover, 100), '%', 'EBE / chiffre d’affaires HT × 100'),
            new Ratio('economic', 'profitability', 'Rentabilité économique', AnalysisRounding::ratio($figures->balance('REX'), $invested, 100), '%', 'résultat d’exploitation / (emplois stables + BFRE) × 100'),
            new Ratio('financial', 'profitability', 'Rentabilité financière', AnalysisRounding::ratio($result, $equity, 100), '%', 'résultat de l’exercice / capitaux propres (postes DA à DL) × 100'),
            new Ratio('commercial', 'profitability', 'Rentabilité commerciale', AnalysisRounding::ratio($result, $turnover, 100), '%', 'résultat de l’exercice / chiffre d’affaires HT × 100'),
            new Ratio('goods', 'rotation', 'Durée de stockage des marchandises', AnalysisRounding::ratio($stock('BD'), $figures->lines('SA', 'SB'), $stockDays), 'jours', $stockWord.' de marchandises (BD) / coût d’achat des marchandises vendues (SA + SB) × '.$period),
            new Ratio('materials', 'rotation', 'Durée de stockage des matières', AnalysisRounding::ratio($stock('BA'), $figures->lines('SC', 'SD'), $stockDays), 'jours', $stockWord.' de matières (BA) / consommation de matières (SC + SD) × '.$period),
            new Ratio('customers', 'rotation', 'Crédit clients', null === $ttc ? null : AnalysisRounding::ratio($figures->gross('BF')->plus($retreatments->discountedBills), $turnover, BigRational::of($days)->dividedBy($ttc)), 'jours', '(clients BF + effets escomptés non échus) / chiffre d’affaires TTC × '.$period),
            new Ratio('suppliers', 'rotation', 'Crédit fournisseurs', null === $ttc ? null : AnalysisRounding::ratio($figures->gross('FG'), $purchases, BigRational::of($days)->dividedBy($ttc)), 'jours', 'fournisseurs FG / achats TTC (SA + SC + SE) × '.$period),
        ];
    }

    /**
     * The days of the period from `start` to `end` (both included) in the commercial year (30/360,
     * the European convention): a whole exercise is 360 days, a first quarter 90.
     */
    public static function commercialDays(\DateTimeImmutable $start, \DateTimeImmutable $end): int
    {
        $after = $end->modify('+1 day');
        $day = static fn (\DateTimeImmutable $date): int => min(30, (int) $date->format('j'));

        return ((int) $after->format('Y') - (int) $start->format('Y')) * 360 + ((int) $after->format('n') - (int) $start->format('n')) * 30 + $day($after) - $day($start);
    }
}
