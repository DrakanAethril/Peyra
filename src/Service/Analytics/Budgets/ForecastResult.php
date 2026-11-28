<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\ForecastBasis;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * A sales forecast calculated (lot 5, step 5.3): the least-squares line with the sums it is drawn
 * from, each observed period, the seasonal coefficients (the mean of each season's ratios, then
 * corrected so that they add up to the number of seasons), and the forecasts.
 */
final readonly class ForecastResult
{
    /**
     * @param list<ForecastRow>          $rows
     * @param array<int, BigRational>    $rawCoefficients       by season, the mean of its ratios (exact)
     * @param array<int, BigDecimal>     $coefficients          by season, corrected and rounded
     * @param array<int, string>         $seasonLabels          by season
     * @param list<ForecastPoint>        $forecasts
     */
    public function __construct(
        public int $seasons,
        public ForecastBasis $basis,
        public int $n,
        public BigDecimal $sumT,
        public BigDecimal $sumY,
        public BigDecimal $sumTY,
        public BigDecimal $sumT2,
        public BigRational $meanT,
        public BigRational $meanY,
        public BigDecimal $a,
        public BigDecimal $b,
        public array $rows,
        public array $rawCoefficients,
        public BigRational $rawSum,
        public array $coefficients,
        public array $seasonLabels,
        public array $forecasts,
    ) {
    }

    /**
     * Every figure a student finds, by cell id, in hundredths (a ratio typed like an amount):
     * a and b, each moving average, each coefficient, each forecast.
     *
     * @return array<string, Money>
     */
    public function cells(): array
    {
        $hundredths = static fn (BigDecimal $value): Money => Money::cents($value->toScale(2)->getUnscaledValue()->toInt());
        $cells = ['forecast.a' => $hundredths($this->a), 'forecast.b' => $hundredths($this->b)];
        foreach ($this->rows as $row) {
            if (null !== $row->movingAverage) {
                $cells['forecast.mm.'.$row->t] = $hundredths($row->movingAverage);
            }
        }
        if ($this->seasons > 1) {
            foreach ($this->coefficients as $season => $coefficient) {
                $cells['forecast.cs.'.$season] = $hundredths($coefficient);
            }
        }
        foreach ($this->forecasts as $point) {
            $cells['forecast.f.'.$point->t] = $hundredths($point->forecast);
        }

        return $cells;
    }
}
