<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\ForecastBasis;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The sales forecast (lot 5, step 5.3), a pure function over the observed series:
 *
 * - the least-squares line y = a t + b on the ranks t = 1 … n: a = (Σty − n·t̄·ȳ) ÷ (Σt² − n·t̄²),
 *   b = ȳ − a·t̄, each rounded to two decimals (BudgetRounding), the trend of rank t = a t + b;
 * - the centred moving averages of order p (the number of seasons): for an even p, half the two
 *   ends plus the p − 1 periods between, divided by p;
 * - each period's ratio: the observation divided by its trend, or by its moving average
 *   (ForecastBasis); a season's coefficient is the mean of its ratios, then multiplied by
 *   p ÷ (the sum of the means) so that the coefficients add up to p, rounded to two decimals;
 * - a forecast is the trend of its rank times its season's coefficient, to two decimals.
 *
 * One season a year has no seasonality: the coefficient is 1 and the forecast is the trend.
 */
final class SalesForecast
{
    public const array SEASONS = [1, 2, 4, 12];

    public static function compute(ForecastInput $input): ForecastResult
    {
        $p = $input->seasons;
        if (!\in_array($p, self::SEASONS, true)) {
            throw new BudgetRefused('Le nombre de saisons par an est 1, 2, 4 ou 12.');
        }
        $y = $input->observations;
        $n = \count($y);
        if ($n < 2) {
            throw new BudgetRefused('Saisissez au moins deux observations : une droite ne passe pas par un seul point.');
        }
        $seasonal = $p > 1;
        if ($seasonal && ForecastBasis::Trend === $input->basis && $n < $p) {
            throw new BudgetRefused(\sprintf('Il faut une observation au moins par saison : %d au moins.', $p));
        }
        if ($seasonal && ForecastBasis::MovingAverage === $input->basis && $n < 2 * $p) {
            throw new BudgetRefused(\sprintf('Les moyennes mobiles centrées d’ordre %d demandent %d observations au moins, pour que chaque saison en ait une.', $p, 2 * $p));
        }
        if ($input->horizon < 1 || $input->horizon > 24) {
            throw new BudgetRefused('Prévoyez de 1 à 24 périodes.');
        }

        $sumT = BigDecimal::zero();
        $sumY = BigDecimal::zero();
        $sumTY = BigDecimal::zero();
        $sumT2 = BigDecimal::zero();
        foreach ($y as $index => $value) {
            $t = $index + 1;
            $sumT = $sumT->plus($t);
            $sumY = $sumY->plus($value);
            $sumTY = $sumTY->plus($value->multipliedBy($t));
            $sumT2 = $sumT2->plus($t * $t);
        }
        $meanT = BigRational::ofFraction($n + 1, 2);
        $meanY = BigRational::of($sumY)->dividedBy($n);
        $covariance = BigRational::of($sumTY)->minus($meanT->multipliedBy($meanY)->multipliedBy($n));
        $variance = BigRational::of($sumT2)->minus($meanT->multipliedBy($meanT)->multipliedBy($n));
        $exactA = $covariance->dividedBy($variance);
        $a = BudgetRounding::hundredths($exactA);
        $b = BudgetRounding::hundredths($meanY->minus($exactA->multipliedBy($meanT)));
        $trend = static fn (int $t): BigDecimal => $a->multipliedBy($t)->plus($b);

        $moving = [];
        if ($seasonal) {
            $half = intdiv($p, 2);
            for ($t = $half + 1; $t <= $n - $half; ++$t) {
                $sum = BigRational::zero();
                for ($k = $t - $half; $k <= $t + $half; ++$k) {
                    $value = BigRational::of($y[$k - 1]);
                    $sum = $sum->plus($k === $t - $half || $k === $t + $half ? $value->dividedBy(2) : $value);
                }
                $moving[$t] = BudgetRounding::hundredths($sum->dividedBy($p));
            }
        }

        $rows = [];
        $ratios = [];
        foreach ($y as $index => $value) {
            $t = $index + 1;
            $season = $input->season($t);
            $base = ForecastBasis::MovingAverage === $input->basis ? ($moving[$t] ?? null) : $trend($t);
            $ratio = null;
            if ($seasonal && null !== $base) {
                if (!$base->isPositive()) {
                    throw new BudgetRefused(\sprintf('%s : %s n’est pas positive, le rapport ne se calcule pas.', $input->label($t), ForecastBasis::MovingAverage === $input->basis ? 'la moyenne mobile' : 'la tendance'));
                }
                $ratio = BigRational::of($value)->dividedBy($base);
                $ratios[$season][] = $ratio;
            }
            $rows[] = new ForecastRow($t, $input->label($t), $season, $value, $trend($t), $moving[$t] ?? null, $ratio);
        }

        $raw = [];
        $coefficients = [];
        $labels = [];
        $rawSum = BigRational::zero();
        for ($season = 1; $season <= $p; ++$season) {
            $labels[$season] = $seasonal ? $input->seasonLabel($season) : 'Année';
            if ($seasonal) {
                $mean = BigRational::zero();
                foreach ($ratios[$season] ?? [] as $ratio) {
                    $mean = $mean->plus($ratio);
                }
                $raw[$season] = $mean->dividedBy(\count($ratios[$season] ?? [1]));
            } else {
                $raw[$season] = BigRational::of(1);
            }
            $rawSum = $rawSum->plus($raw[$season]);
        }
        foreach ($raw as $season => $mean) {
            $coefficients[$season] = BudgetRounding::hundredths($mean->multipliedBy($p)->dividedBy($rawSum));
        }

        $forecasts = [];
        for ($t = $n + 1; $t <= $n + $input->horizon; ++$t) {
            $season = $input->season($t);
            $forecasts[] = new ForecastPoint($t, $input->label($t), $season, $trend($t), $coefficients[$season], BudgetRounding::hundredths($trend($t)->multipliedBy($coefficients[$season])));
        }

        return new ForecastResult($p, $input->basis, $n, $sumT, $sumY, $sumTY, $sumT2, $meanT, $meanY, $a, $b, $rows, $raw, $rawSum, $coefficients, $labels, $forecasts);
    }
}
