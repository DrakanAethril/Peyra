<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use Brick\Math\BigDecimal;

/** A forecast period (lot 5, step 5.3): its rank, label, season, trend, coefficient and forecast. */
final readonly class ForecastPoint
{
    public function __construct(
        public int $t,
        public string $label,
        public int $season,
        public BigDecimal $trend,
        public BigDecimal $coefficient,
        public BigDecimal $forecast,
    ) {
    }
}
