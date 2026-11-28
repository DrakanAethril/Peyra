<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use Brick\Math\BigDecimal;

/** A section's share in a ventilation: its code, its axis's, the rate in percent (exact decimal). */
final readonly class AnalyticShare
{
    public function __construct(
        public string $section,
        public string $axis,
        public BigDecimal $rate,
    ) {
    }
}
