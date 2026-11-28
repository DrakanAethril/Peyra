<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigRational;

/**
 * One date (end of year k; 0 the start) of a way of financing: what is paid out, what is deductible
 * from the taxable profit and the tax it saves, the net outflow and its discounted value.
 */
final readonly class FinancingDate
{
    public function __construct(
        public int $date,
        public Money $outflow,
        public Money $deductible,
        public Money $saving,
        public BigRational $coefficient,
        public Money $discounted,
    ) {
    }

    public function net(): Money
    {
        return $this->outflow->minus($this->saving);
    }
}
