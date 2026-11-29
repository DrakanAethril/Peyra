<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The corporate tax of an exercise (step 3.7a), pure over whole euros and exact rates (art. 219 I of
 * the CGI, as the millésime gives it):
 *
 * - the SMEs' reduced rate applies when the turnover excluding VAT, brought to twelve months, is at most
 *   the millésime's ceiling and the capital is fully paid up and held at 75 % at least by natural
 *   persons (a fact of the company the person states);
 * - it applies to the profit up to its ceiling, brought to the exercise's months (42 500 € for twelve),
 *   the rest at the normal rate;
 * - each part's tax is exact; the tax is their sum rounded once to the euro (CorporateTaxRounding).
 */
final class CorporateTaxCalculator
{
    /**
     * @param int $taxableProfit the 2058-A's taxable profit, in whole euros
     * @param int $months        the exercise's length in months (12 for a calendar year)
     * @param int $turnover      the exercise's net turnover, in whole euros
     */
    public static function compute(CorporateTaxRules $rules, int $taxableProfit, int $months, int $turnover, bool $smeCapital): CorporateTaxComputation
    {
        $months = max(1, $months);
        $taxable = max(0, $taxableProfit);
        $annualTurnover = CorporateTaxRounding::whole(BigDecimal::of($turnover)->multipliedBy(12)->dividedBy($months, 2, RoundingMode::HalfUp));
        $ceiling = CorporateTaxRounding::whole(BigDecimal::of($rules->reducedProfitCeiling)->multipliedBy($months)->dividedBy(12, 2, RoundingMode::HalfUp));
        $reasons = [];
        if (!$smeCapital) {
            $reasons[] = 'le capital n’est pas déclaré entièrement libéré et détenu à 75 % au moins par des personnes physiques';
        }
        if ($annualTurnover > $rules->turnoverCeiling) {
            $reasons[] = 'le chiffre d’affaires ramené à douze mois dépasse le plafond';
        }
        $applies = [] === $reasons;
        $reducedBase = $applies ? min($taxable, $ceiling) : 0;
        $normalBase = $taxable - $reducedBase;
        $reducedTax = BigDecimal::of($reducedBase)->multipliedBy($rules->reducedRate);
        $normalTax = BigDecimal::of($normalBase)->multipliedBy($rules->normalRate);

        return new CorporateTaxComputation(
            $taxable,
            $months,
            $turnover,
            $annualTurnover,
            $ceiling,
            $applies,
            $reasons,
            $reducedBase,
            $rules->reducedRate,
            $reducedTax,
            $normalBase,
            $rules->normalRate,
            $normalTax,
            CorporateTaxRounding::whole($reducedTax->plus($normalTax)),
        );
    }

    /** An exercise's length in calendar months, as its periods cut it (12 for a calendar year). */
    public static function months(\DateTimeImmutable $start, \DateTimeImmutable $end): int
    {
        return ((int) $end->format('Y') * 12 + (int) $end->format('n')) - ((int) $start->format('Y') * 12 + (int) $start->format('n')) + 1;
    }
}
