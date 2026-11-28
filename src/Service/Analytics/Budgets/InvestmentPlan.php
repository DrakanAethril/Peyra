<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;

/** A line of the budget of investments (lot 5, step 5.3): its VAT, what is paid, and its monthly depreciation. */
final readonly class InvestmentPlan
{
    /** @param list<Money> $depreciation one per month of the budget */
    public function __construct(
        public Investment $investment,
        public Money $vat,
        public Money $paid,
        public Money $monthly,
        public array $depreciation,
    ) {
    }

    public function depreciationTotal(): Money
    {
        return Money::sum($this->depreciation);
    }
}
