<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\SickPayOrigin;
use Brick\Math\BigDecimal;

/** What one regime pays for one day of sick leave: the rate of one of its periods (1 the first, 2 the second…). */
final readonly class SickPayRight
{
    public function __construct(public SickPayOrigin $origin, public int $period, public BigDecimal $rate)
    {
    }

    public function sameAs(self $other): bool
    {
        return $this->origin === $other->origin && $this->period === $other->period && $this->rate->isEqualTo($other->rate);
    }
}
