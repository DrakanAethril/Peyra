<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\BigRational;

/**
 * The reciprocal services between auxiliary centres (lot 5, step 5.2), a pure function: each
 * auxiliary's total is its primary charges plus its shares of the other auxiliaries' totals,
 * T_i = P_i + Σ_j k_ji × T_j - a system of linear equations, solved by Gaussian elimination in
 * exact fractions (BigRational): no float, no rounding before the result is known.
 */
final class ReciprocalServices
{
    /**
     * @param array<string, BigNumber>                 $primary by auxiliary centre, its primary charges
     * @param array<string, array<string, BigDecimal>> $keys    by auxiliary centre, its rates in percent by recipient (principal ones included)
     *
     * @return array<string, BigRational> by auxiliary centre, its exact total
     */
    public static function solve(array $primary, array $keys): array
    {
        $codes = array_keys($primary);
        $size = \count($codes);
        // (I − K) T = P, where K[i][j] is the share of j's total that i receives.
        $matrix = [];
        foreach ($codes as $i => $receiver) {
            $row = [];
            foreach ($codes as $j => $giver) {
                $rate = BigRational::of($keys[$giver][$receiver] ?? 0)->dividedBy(100);
                $row[$j] = ($i === $j ? BigRational::of(1) : BigRational::zero())->minus($rate);
            }
            $row[$size] = BigRational::of($primary[$receiver]);
            $matrix[$i] = $row;
        }

        for ($column = 0; $column < $size; ++$column) {
            $pivot = null;
            for ($row = $column; $row < $size; ++$row) {
                if (!$matrix[$row][$column]->isZero()) {
                    $pivot = $row;
                    break;
                }
            }
            if (null === $pivot) {
                throw new CostStudyRefused('Les centres auxiliaires se renvoient toutes leurs charges entre eux : les prestations réciproques n’ont pas de solution. Une partie de leurs charges doit aller à un centre principal.');
            }
            [$matrix[$column], $matrix[$pivot]] = [$matrix[$pivot], $matrix[$column]];
            $lead = $matrix[$column][$column];
            for ($k = $column; $k <= $size; ++$k) {
                $matrix[$column][$k] = $matrix[$column][$k]->dividedBy($lead);
            }
            for ($row = 0; $row < $size; ++$row) {
                $factor = $matrix[$row][$column];
                if ($row === $column || $factor->isZero()) {
                    continue;
                }
                for ($k = $column; $k <= $size; ++$k) {
                    $matrix[$row][$k] = $matrix[$row][$k]->minus($factor->multipliedBy($matrix[$column][$k]));
                }
            }
        }

        $totals = [];
        foreach ($codes as $i => $code) {
            $totals[$code] = $matrix[$i][$size];
        }

        return $totals;
    }
}
