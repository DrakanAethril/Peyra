<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * An observed period of a sales forecast (lot 5, step 5.3): its rank, its label and season, the
 * observation, the trend of the least-squares line, the centred moving average when the period has
 * one, and the ratio the seasonal coefficient is worked out from (exact; null when the basis gives
 * the period none).
 */
final readonly class ForecastRow
{
    public function __construct(
        public int $t,
        public string $label,
        public int $season,
        public BigDecimal $observed,
        public BigDecimal $trend,
        public ?BigDecimal $movingAverage,
        public ?BigRational $ratio,
    ) {
    }
}
