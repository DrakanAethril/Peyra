<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The rational imputation of a principal centre's fixed charges (lot 5, step 5.2b): its actual
 * activity (the study's number of units of work) against its normal activity, the coefficient,
 * the fixed charges imputed (fixed × actual ÷ normal), the difference of imputation (imputed −
 * fixed: negative, a cost of under-activity - « coût du chômage » -; positive, a bonus of
 * over-activity), the charges imputed in all and the cost of the unit of work they give.
 */
final readonly class RationalRow
{
    public function __construct(
        public CentreSplit $split,
        public BigDecimal $actual,
        public BigDecimal $normal,
        public BigDecimal $coefficient,
        public Money $imputedFixed,
        public Money $difference,
        public Money $imputed,
        public ?Money $unitCost,
    ) {
    }

    public function isUnderActivity(): bool
    {
        return $this->difference->isNegative();
    }
}
