<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use Brick\Math\BigDecimal;

/**
 * The corporate tax of an exercise as CorporateTaxCalculator works it out: the share of the taxable
 * profit at the SMEs' reduced rate and the rest at the normal rate, each part's exact tax in euros,
 * the tax rounded once to the euro, and why the reduced rate applies or not.
 */
final readonly class CorporateTaxComputation
{
    /** @param list<string> $reasons why the reduced rate does not apply (empty when it does) */
    public function __construct(
        public int $taxableProfit,
        public int $months,
        public int $turnover,
        public int $annualTurnover,
        public int $reducedCeiling,
        public bool $reducedRateApplies,
        public array $reasons,
        public int $reducedBase,
        public BigDecimal $reducedRate,
        public BigDecimal $reducedTax,
        public int $normalBase,
        public BigDecimal $normalRate,
        public BigDecimal $normalTax,
        public int $tax,
    ) {
    }
}
