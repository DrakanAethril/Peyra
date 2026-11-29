<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * An investment project's hypotheses (step 5.5): its cost (excluding VAT), depreciated straight line
 * over its life; the working capital it needs at the start, recovered at the end; its resale value
 * at the end; the discount and income tax rates in percent; and, year by year, the revenue and the
 * cash charges it brings (one per year of its life).
 */
final readonly class ProjectInput
{
    /**
     * @param list<Money> $revenues
     * @param list<Money> $charges
     */
    public function __construct(
        public Money $amount,
        public int $years,
        public Money $residual,
        public Money $workingCapital,
        public BigDecimal $discountRate,
        public BigDecimal $taxRate,
        public array $revenues,
        public array $charges,
    ) {
        if ($years < 1 || \count($revenues) !== $years || \count($charges) !== $years) {
            throw new \InvalidArgumentException('A project has one revenue and one charge a year of its life.');
        }
    }

    /** The capital invested at the start: the cost and the working capital. */
    public function capital(): Money
    {
        return $this->amount->plus($this->workingCapital);
    }

    /** @return list<Money> the straight-line depreciation of each year, adding up to the cost */
    public function depreciation(): array
    {
        return InvestmentRounding::evenly($this->amount, $this->years);
    }
}
