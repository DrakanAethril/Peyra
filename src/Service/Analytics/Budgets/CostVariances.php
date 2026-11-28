<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The variances on costs (lot 5, step 5.3), a pure function over the actual production and the
 * elements of the standard cost - the textbook's, a positive variance being unfavourable:
 *
 * - the standard cost of the actual production: standard quantity per unit × units produced, at
 *   the standard price; global variance = actual cost − that;
 * - a direct charge: quantity = (actual quantity − standard quantity) × standard price, price =
 *   actual cost − actual quantity × standard price;
 * - a centre, against its flexible budget at the actual activity (fixed charges + variable cost of a
 *   unit × actual activity, the variable cost being the standard cost less fixed ÷ normal activity):
 *   budget = actual cost − flexible budget, activity = flexible budget − actual activity × standard
 *   cost (the fixed charges the activity under or over the normal one leaves unabsorbed), yield =
 *   (actual activity − standard activity) × standard cost.
 */
final class CostVariances
{
    /** @param list<CostElement> $elements */
    public static function compute(BigDecimal $production, array $elements): CostVarianceResult
    {
        $rows = [];
        foreach ($elements as $element) {
            $standardQuantity = $element->standardQuantity->multipliedBy($production);
            $standardCost = BudgetRounding::times($standardQuantity, $element->standardPrice);
            $atStandardPrice = BudgetRounding::times($element->actualQuantity, $element->standardPrice);
            $global = $element->actualCost->minus($standardCost);
            if (!$element->centre) {
                $rows[] = new CostVarianceRow($element, $standardQuantity, $standardCost, $atStandardPrice, null, $global, $atStandardPrice->minus($standardCost), $element->actualCost->minus($atStandardPrice), null);
                continue;
            }
            if (!$element->normal->isPositive()) {
                throw new BudgetRefused(\sprintf('Le centre « %s » demande son activité normale.', $element->label));
            }
            $variable = BigRational::of($element->standardPrice->cents)->minus(BigRational::of($element->fixed->cents)->dividedBy($element->normal));
            $flexible = BudgetRounding::cents(BigRational::of($element->fixed->cents)->plus($variable->multipliedBy($element->actualQuantity))->dividedBy(100));
            $rows[] = new CostVarianceRow($element, $standardQuantity, $standardCost, $atStandardPrice, $flexible, $global, $atStandardPrice->minus($standardCost), $element->actualCost->minus($flexible), $flexible->minus($atStandardPrice));
        }

        return new CostVarianceResult($production, $rows);
    }
}
