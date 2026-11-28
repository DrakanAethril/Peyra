<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** The variances on costs calculated (lot 5, step 5.3): one row per element of the standard cost. */
final readonly class CostVarianceResult
{
    /** @param list<CostVarianceRow> $rows */
    public function __construct(
        public BigDecimal $production,
        public array $rows,
    ) {
    }

    public function standardTotal(): Money
    {
        return Money::sum(array_map(static fn (CostVarianceRow $row): Money => $row->standardCost, $this->rows));
    }

    public function actualTotal(): Money
    {
        return Money::sum(array_map(static fn (CostVarianceRow $row): Money => $row->element->actualCost, $this->rows));
    }

    public function globalTotal(): Money
    {
        return $this->actualTotal()->minus($this->standardTotal());
    }

    /** @return array<string, Money> every figure a student finds, by cell id */
    public function cells(): array
    {
        $cells = [];
        foreach ($this->rows as $i => $row) {
            $cells['variance.cost.'.$i.'.standard'] = $row->standardCost;
            $cells['variance.cost.'.$i.'.global'] = $row->global;
            $cells['variance.cost.'.$i.'.quantity'] = $row->quantity;
            $cells['variance.cost.'.$i.'.price'] = $row->price;
            if (null !== $row->activity) {
                $cells['variance.cost.'.$i.'.activity'] = $row->activity;
            }
        }

        return $cells;
    }
}
