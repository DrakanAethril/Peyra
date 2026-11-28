<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * A principal centre's charges split into variable and fixed (lot 5, step 5.2b): its total after
 * the secondary distribution, the variable share the study gives it, the variable part (the total
 * at that share, CostRounding::cents) and the fixed part (what is left, so the two add up), and per
 * unit of work - when the centre has a number of units - the variable and the fixed cost of the
 * unit (each part ÷ the number, CostRounding::per). Its normal activity, when given, is what the
 * rational imputation of its fixed charges reads.
 */
final readonly class CentreSplit
{
    private function __construct(
        public CostCentre $centre,
        public Money $total,
        public BigDecimal $variableRate,
        public Money $variable,
        public Money $fixed,
        public ?Money $variableUnit,
        public ?Money $fixedUnit,
        public ?BigDecimal $normal,
    ) {
    }

    /** @param BigDecimal $variableRate in percent, 0 to 100 */
    public static function of(CostCentre $centre, Money $total, BigDecimal $variableRate, ?BigDecimal $normal = null): self
    {
        $variable = CostRounding::cents(BigRational::of($total->toDecimal())->multipliedBy($variableRate)->dividedBy(100));
        $fixed = $total->minus($variable);
        $units = $centre->quantity;

        return new self(
            $centre,
            $total,
            $variableRate,
            $variable,
            $fixed,
            null === $units ? null : CostRounding::per($variable, $units),
            null === $units ? null : CostRounding::per($fixed, $units),
            $normal,
        );
    }
}
