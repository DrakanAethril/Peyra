<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The variances on turnover and on margin (lot 5, step 5.3), a pure function - the textbook's
 * decomposition, a positive variance being favourable:
 *
 * - turnover: global = actual − budget = price (Σ (actual turnover − actual quantity × budget
 *   price)) + volume (Σ actual quantity × budget price − budget turnover); the volume splits into
 *   quantity ((total actual quantity − total budget quantity) × budget average price) and
 *   composition (the rest: the mix sold differs from the budget's);
 * - margin, read at the standard costs: global = unit margin (Σ actual margin − actual quantity ×
 *   budget unit margin) + volume, split the same way at the budget's average unit margin.
 */
final class SalesVariances
{
    /** @param list<SalesVarianceProduct> $products */
    public static function compute(array $products): SalesVarianceResult
    {
        $budgetQuantity = BigDecimal::sum(BigDecimal::zero(), ...array_map(static fn (SalesVarianceProduct $p): BigDecimal => $p->budgetQuantity, $products));
        $actualQuantity = BigDecimal::sum(BigDecimal::zero(), ...array_map(static fn (SalesVarianceProduct $p): BigDecimal => $p->actualQuantity, $products));
        $sum = static fn (callable $of): Money => Money::sum(array_map($of, $products));

        $budget = $sum(static fn (SalesVarianceProduct $p): Money => $p->budgetRevenue());
        $actual = $sum(static fn (SalesVarianceProduct $p): Money => $p->actualRevenue);
        $atBudgetPrice = $sum(static fn (SalesVarianceProduct $p): Money => $p->actualAtBudgetPrice());
        $turnover = self::split($budget, $actual, $atBudgetPrice, $budgetQuantity, $actualQuantity);

        $budgetMargin = $sum(static fn (SalesVarianceProduct $p): Money => $p->budgetMargin());
        $actualMargin = $sum(static fn (SalesVarianceProduct $p): Money => $p->actualMargin());
        $atBudgetMargin = $sum(static fn (SalesVarianceProduct $p): Money => $p->actualAtBudgetMargin());
        $margin = self::split($budgetMargin, $actualMargin, $atBudgetMargin, $budgetQuantity, $actualQuantity);

        return new SalesVarianceResult($products, $budgetQuantity, $actualQuantity, $turnover, $margin);
    }

    /**
     * @return array{budget: Money, actual: Money, average: ?Money, global: Money, unit: Money, volume: Money, quantity: Money, composition: Money}
     */
    private static function split(Money $budget, Money $actual, Money $atBudget, BigDecimal $budgetQuantity, BigDecimal $actualQuantity): array
    {
        $volume = $atBudget->minus($budget);
        $quantity = Money::zero();
        $average = null;
        if (!$budgetQuantity->isZero()) {
            $exact = BigRational::of($budget->cents)->dividedBy($budgetQuantity);
            $average = BudgetRounding::cents($exact->dividedBy(100));
            $quantity = BudgetRounding::cents($exact->multipliedBy($actualQuantity->minus($budgetQuantity))->dividedBy(100));
        }

        return [
            'budget' => $budget,
            'actual' => $actual,
            'average' => $average,
            'global' => $actual->minus($budget),
            'unit' => $actual->minus($atBudget),
            'volume' => $volume,
            'quantity' => $quantity,
            'composition' => $volume->minus($quantity),
        ];
    }
}
