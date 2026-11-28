<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use Brick\Math\BigDecimal;

/**
 * A material's needs, month by month (lot 5, step 5.3): the production of each product times the
 * quantity its nomenclature names, the calculation written out.
 */
final readonly class MaterialNeed
{
    /**
     * @param list<BigDecimal> $needs
     * @param list<string>     $formulas one per month
     */
    public function __construct(
        public string $code,
        public string $label,
        public array $needs,
        public array $formulas,
    ) {
    }

    public function total(): BigDecimal
    {
        return BigDecimal::sum(BigDecimal::zero(), ...$this->needs);
    }
}
