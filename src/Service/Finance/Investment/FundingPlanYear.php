<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;

/** One year of the financing plan (year 0: the start): resources, uses, their gap and the cash at the year's end. */
final readonly class FundingPlanYear
{
    public function __construct(
        public int $year,
        public Money $caf,
        public Money $contribution,
        public Money $borrowed,
        public Money $residual,
        public Money $recovered,
        public Money $investment,
        public Money $workingCapital,
        public Money $repayment,
        public Money $closingCash,
    ) {
    }

    public function resources(): Money
    {
        return $this->caf->plus($this->contribution)->plus($this->borrowed)->plus($this->residual)->plus($this->recovered);
    }

    public function uses(): Money
    {
        return $this->investment->plus($this->workingCapital)->plus($this->repayment);
    }

    public function gap(): Money
    {
        return $this->resources()->minus($this->uses());
    }
}
