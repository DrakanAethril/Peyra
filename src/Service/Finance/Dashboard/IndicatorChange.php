<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** How an indicator moved from the previous window: the difference (an amount or days) and in percent of the previous figure. */
final readonly class IndicatorChange
{
    public function __construct(
        public Money|int $difference,
        public ?BigDecimal $percent,
    ) {
    }
}
