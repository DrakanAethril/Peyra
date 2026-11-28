<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A budget's tables of sales, production and supply calculated (lot 5, step 5.3): the months, each
 * product's lines, the materials' needs, and the supply budget of each material whose supply is
 * planned.
 */
final readonly class BudgetResult
{
    /**
     * @param list<\DateTimeImmutable> $months
     * @param list<ProductPlan>        $products
     * @param list<MaterialNeed>       $needs
     * @param list<SupplyPlan>         $supplies
     */
    public function __construct(
        public array $months,
        public array $products,
        public array $needs,
        public array $supplies,
    ) {
    }

    /** @return list<Money> the sales of all the products, month by month */
    public function salesByMonth(): array
    {
        $totals = [];
        foreach ($this->months as $m => $month) {
            $totals[] = Money::sum(array_map(static fn (ProductPlan $plan): Money => $plan->amounts[$m], $this->products));
        }

        return $totals;
    }

    public function salesTotal(): Money
    {
        return Money::sum($this->salesByMonth());
    }

    /** @return list<Money> the purchases of all the planned materials, month by month */
    public function purchasesByMonth(): array
    {
        $totals = [];
        foreach ($this->months as $m => $month) {
            $totals[] = Money::sum(array_map(static fn (SupplyPlan $plan): Money => $plan->months[$m]->purchases ?? Money::zero(), array_values(array_filter($this->supplies, static fn (SupplyPlan $plan): bool => [] !== $plan->months))));
        }

        return $totals;
    }

    /**
     * Every figure a student finds, by cell id: amounts in cents, quantities and ratios in
     * hundredths (typed like amounts).
     *
     * @return array<string, Money>
     */
    public function cells(): array
    {
        $hundredths = static fn (BigDecimal $value): Money => Money::cents(BudgetRounding::hundredths($value)->getUnscaledValue()->toInt());
        $cells = [];
        foreach ($this->products as $plan) {
            $code = $plan->product->code;
            foreach ($plan->amounts as $m => $amount) {
                $cells['sales.'.$code.'.'.$m] = $amount;
                $cells['production.'.$code.'.'.$m] = $hundredths($plan->production[$m]);
            }
        }
        foreach ($this->salesByMonth() as $m => $total) {
            $cells['sales.total.'.$m] = $total;
        }
        foreach ($this->needs as $need) {
            foreach ($need->needs as $m => $quantity) {
                $cells['need.'.$need->code.'.'.$m] = $hundredths($quantity);
            }
        }
        foreach ($this->supplies as $plan) {
            $code = $plan->material->code;
            if (null !== $plan->wilson) {
                $cells['wilson.'.$code.'.q'] = $hundredths($plan->wilson->quantity);
                $cells['wilson.'.$code.'.n'] = $hundredths($plan->wilson->orders);
                $cells['wilson.'.$code.'.cost'] = $plan->wilson->totalCost();
            }
            foreach ($plan->months as $m => $month) {
                $cells['supply.'.$code.'.closing.'.$m] = $hundredths($month->closing);
                $cells['supply.'.$code.'.purchase.'.$m] = $month->purchases;
            }
        }

        return $cells;
    }
}
