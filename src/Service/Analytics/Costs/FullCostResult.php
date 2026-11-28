<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;

/**
 * A full-cost study calculated (lot 5, step 5.2): the centres in the table's order, the table of
 * distribution, the reciprocal services' equations and their solution, each principal centre's
 * total and cost of the unit of work, the costs of each product, the summary of the analytic
 * results and what each centre passed to the products studied.
 */
final readonly class FullCostResult
{
    /**
     * @param list<CostCentre>         $centres      auxiliaries first, then supply, production, distribution
     * @param list<DistributionRow>    $distribution
     * @param list<string>             $equations    one per auxiliary centre giving to another
     * @param array<string, Money>     $solutions    by auxiliary centre serving another, its total as the equations give it, to the cent
     * @param array<string, Money>     $auxiliaryTotals by auxiliary centre, what it gives: its primary charges and what it received
     * @param array<string, Money>     $totals       by principal centre, after the secondary distribution
     * @param array<string, Money|null> $unitCosts   by principal centre, the cost of its unit of work
     * @param list<ProductCosts>       $products
     * @param list<AbsorptionRow>      $absorption
     */
    public function __construct(
        public array $centres,
        public array $distribution,
        public array $equations,
        public array $solutions,
        public array $auxiliaryTotals,
        public array $totals,
        public array $unitCosts,
        public array $products,
        public array $absorption,
    ) {
    }

    /** @return list<CostCentre> */
    public function principals(): array
    {
        return array_values(array_filter($this->centres, static fn (CostCentre $centre): bool => $centre->role->isPrincipal()));
    }

    public function totalSales(): Money
    {
        return Money::sum(array_map(static fn (ProductCosts $costs): Money => $costs->salesLine()->amount, $this->products));
    }

    public function totalCostPrice(): Money
    {
        return Money::sum(array_map(static fn (ProductCosts $costs): Money => $costs->costPriceLine()->amount, $this->products));
    }

    public function totalResult(): Money
    {
        return Money::sum(array_map(static fn (ProductCosts $costs): Money => $costs->resultLine()->amount, $this->products));
    }

    /**
     * Every figure a student finds by calculation, by cell id - what a table « à remplir » asks for at
     * « Aucun filet », and what their figures are compared with.
     *
     * @return array<string, Money>
     */
    public function cells(): array
    {
        $cells = [];
        foreach ($this->distribution as $row) {
            foreach ($row->cells as $code => $cell) {
                $cells[$cell] = $row->amounts[$code] ?? Money::zero();
            }
        }
        foreach ($this->unitCosts as $code => $cost) {
            if (null !== $cost) {
                $cells['uo.'.$code] = $cost;
            }
        }
        foreach ($this->products as $costs) {
            foreach ($costs->tables() as $lines) {
                foreach ($lines as $line) {
                    if ('' === $line->id) {
                        continue;
                    }
                    $cells[$line->id] = $line->amount;
                    if ($line->total && null !== $line->unit) {
                        $cells[$line->id.'.unit'] = $line->unit;
                    }
                }
            }
        }

        return $cells;
    }
}
