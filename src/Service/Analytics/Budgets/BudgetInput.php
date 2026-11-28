<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

/**
 * What a budget's tables of sales, production and supply are calculated from (lot 5, step 5.3):
 * its first month and number of months, its products, the materials whose supply is planned, and
 * the label of every article a nomenclature names.
 */
final readonly class BudgetInput
{
    /**
     * @param list<BudgetProduct>   $products
     * @param list<BudgetMaterial>  $materials
     * @param array<string, string> $labels    by article code
     */
    public function __construct(
        public \DateTimeImmutable $firstMonth,
        public int $months,
        public array $products,
        public array $materials,
        public array $labels,
    ) {
    }

    /** @return list<\DateTimeImmutable> the first day of each month of the budget */
    public function monthStarts(): array
    {
        $starts = [];
        for ($m = 0; $m < $this->months; ++$m) {
            $starts[] = $this->firstMonth->modify('+'.$m.' month');
        }

        return $starts;
    }
}
