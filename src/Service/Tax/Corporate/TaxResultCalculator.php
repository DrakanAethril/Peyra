<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use Brick\Math\BigDecimal;

/**
 * The determination of the fiscal result (2058-A), the follow-up of the deficits (2058-B, frame I) and
 * the allocation of the result (2058-C), pure over whole euros:
 *
 * - a sub-total adds the lines it names; Total I (reintegrations, the accounting profit among them)
 *   and Total II (deductions, the accounting loss among them) add every other line of their side;
 * - before the deficits, the result is a profit of I − II, or a deficit of II − I;
 * - the deficits carried forward are imputed on that profit within the millésime's ceiling: all of it
 *   up to the ceiling, then the share of the profit above it (LossCarryforward); the taxable profit is
 *   what remains, a deficit of the exercise is carried forward;
 * - the 2058-C adds its origins and its allocations apart.
 */
final class TaxResultCalculator
{
    /**
     * @param array<string, int> $lines          the lines' values by code, in whole euros (absent: 0)
     * @param int                $carriedForward the deficits still to carry from the previous exercise (K4)
     */
    public static function compute(CorporateTaxForms $forms, CorporateTaxRules $rules, array $lines, int $carriedForward): TaxResult
    {
        $values = [];
        $reintegrations = self::side($forms->reintegrations, $lines, $values);
        $deductions = self::side($forms->deductions, $lines, $values);
        $values[$forms->reintegrationsTotal->code] = $reintegrations;
        $values[$forms->deductionsTotal->code] = $deductions;
        $profit = max(0, $reintegrations - $deductions);
        $loss = max(0, $deductions - $reintegrations);
        $imputed = self::imputable($profit, max(0, $carriedForward), $rules);
        $values[$forms->result['profit']->code] = $profit;
        $values[$forms->result['loss']->code] = $loss;
        $values[$forms->result['imputed']->code] = $imputed;
        $values[$forms->result['taxable']->code] = $profit - $imputed;
        $values[$forms->result['to_carry']->code] = $loss;

        $carried = max(0, $carriedForward);
        $values[$forms->losses['carried_forward']->code] = $carried;
        $values[$forms->losses['imputed']->code] = $imputed;
        $values[$forms->losses['remaining']->code] = $carried - $imputed;
        $values[$forms->losses['year_loss']->code] = $loss;
        $values[$forms->losses['total']->code] = $carried - $imputed + $loss;

        $values[$forms->originsTotal->code] = self::side($forms->origins, $lines, $values);
        $values[$forms->allocationsTotal->code] = self::side($forms->allocations, $lines, $values);

        return new TaxResult($forms, $values);
    }

    /**
     * The deficits carried forward imputed on a profit: within a ceiling, increased by a share of the
     * profit above it (art. 209 I of the CGI), never more than the deficits themselves.
     */
    public static function imputable(int $profit, int $carriedForward, CorporateTaxRules $rules): int
    {
        if ($profit <= 0 || $carriedForward <= 0) {
            return 0;
        }
        $limit = $profit <= $rules->lossCeiling
            ? $profit
            : $rules->lossCeiling + CorporateTaxRounding::whole(BigDecimal::of($profit - $rules->lossCeiling)->multipliedBy($rules->lossExcessShare));

        return min($carriedForward, $limit);
    }

    /**
     * @param list<TaxFormLine>  $lines
     * @param array<string, int> $given
     * @param array<string, int> $values completed with each line and sub-total
     */
    private static function side(array $lines, array $given, array &$values): int
    {
        $inSubtotal = [];
        foreach ($lines as $line) {
            foreach ($line->sum as $code) {
                $inSubtotal[$code] = true;
            }
        }
        foreach ($lines as $line) {
            if (!$line->isSubtotal()) {
                $values[$line->code] = $given[$line->code] ?? 0;
            }
        }
        $total = 0;
        foreach ($lines as $line) {
            if ($line->isSubtotal()) {
                $values[$line->code] = array_sum(array_map(static fn (string $code): int => $values[$code] ?? 0, $line->sum));
            }
            if (!isset($inSubtotal[$line->code])) {
                $total += $values[$line->code];
            }
        }

        return $total;
    }
}
