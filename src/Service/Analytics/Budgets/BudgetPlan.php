<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\FrenchFormat;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The budgets of sales, production and supply (lot 5, step 5.3), a pure function:
 *
 * - sales: each month, quantity × price, to the cent;
 * - production: each month, sales + final stock wanted − initial stock (the previous month's final
 *   stock, the budget's opening stock for the first); a negative production is refused;
 * - needs: each month, Σ production × the material's quantity per unit of the nomenclature;
 * - Wilson: D = the needs of the budget's months brought to a year (× 12 ÷ number of months),
 *   Q* = √(2 D Cl ÷ (p t)), N = D ÷ Q*, period = 360 ÷ N days; costs at Q*;
 * - supply at constant quantity: within a month, consumption runs evenly over its days; when the
 *   stock would fall under the safety stock, the quantity ordered arrives on the day it reaches it
 *   (BudgetRounding::day), ordered the delivery delay before; purchases are what arrives in the
 *   month times the purchase price.
 */
final class BudgetPlan
{
    /** A plan asking for more deliveries than this is a set of hypotheses gone wrong. */
    private const int MAX_DELIVERIES = 400;

    public static function compute(BudgetInput $input): BudgetResult
    {
        $months = $input->monthStarts();
        $plans = [];
        foreach ($input->products as $product) {
            $amounts = [];
            $openings = [];
            $production = [];
            $stock = $product->initialStock;
            foreach ($months as $m => $start) {
                $sold = $product->sales[$m] ?? BigDecimal::zero();
                $final = $product->finalStocks[$m] ?? BigDecimal::zero();
                $made = $sold->plus($final)->minus($stock);
                if ($made->isNegative()) {
                    throw new BudgetRefused(\sprintf('%s, %s : le stock final voulu (%s) est inférieur au stock initial (%s) moins les ventes (%s) ; la production serait négative.', $product->code, FrenchFormat::period($start), FrenchFormat::number($final), FrenchFormat::number($stock), FrenchFormat::number($sold)));
                }
                $amounts[] = BudgetRounding::times($sold, $product->price);
                $openings[] = $stock;
                $production[] = $made;
                $stock = $final;
            }
            $plans[] = new ProductPlan($product, $amounts, $openings, $production);
        }

        $needs = self::needs($input, $plans, \count($months));
        $supplies = [];
        foreach ($input->materials as $material) {
            $need = $needs[$material->code] ?? new MaterialNeed($material->code, $material->label, array_fill(0, \count($months), BigDecimal::zero()), array_fill(0, \count($months), 'aucun produit ne l’emploie'));
            $supplies[] = self::supply($material, $need, $months, $input->months);
        }

        return new BudgetResult($months, $plans, array_values($needs), $supplies);
    }

    /**
     * @param list<ProductPlan> $plans
     *
     * @return array<string, MaterialNeed> by material code (a code always holds a letter), in the order first named
     */
    private static function needs(BudgetInput $input, array $plans, int $count): array
    {
        $quantities = [];
        $formulas = [];
        foreach ($plans as $plan) {
            foreach ($plan->product->materials as $material) {
                $code = $material['code'];
                $quantities[$code] ??= array_fill(0, $count, BigDecimal::zero());
                $formulas[$code] ??= array_fill(0, $count, []);
                foreach ($plan->production as $m => $made) {
                    $quantities[$code][$m] = $quantities[$code][$m]->plus($made->multipliedBy($material['quantity']));
                    $formulas[$code][$m][] = \sprintf('%s %s × %s', $plan->product->code, FrenchFormat::number($made), FrenchFormat::number($material['quantity']));
                }
            }
        }
        $needs = [];
        foreach ($quantities as $code => $byMonth) {
            $code = (string) $code;
            $needs[$code] = new MaterialNeed($code, $input->labels[$code] ?? $code, $byMonth, array_map(static fn (array $terms): string => implode(' + ', $terms), $formulas[$code] ?? []));
        }

        return $needs;
    }

    /** @param list<\DateTimeImmutable> $months */
    private static function supply(BudgetMaterial $material, MaterialNeed $need, array $months, int $monthCount): SupplyPlan
    {
        $wilson = self::wilson($material, $need->total(), $monthCount);
        $quantity = $material->orderQuantity ?? $wilson?->quantity;
        $stock = BigRational::of($material->initialStock);
        $safety = BigRational::of($material->safetyStock);
        $rows = [];
        $deliveries = [];
        foreach ($months as $m => $start) {
            $consumed = BigRational::of($need->needs[$m]);
            $days = (int) $start->format('t');
            $opening = $stock;
            $at = BigRational::zero();
            $delivered = BigDecimal::zero();
            $count = 0;
            while ($stock->minus($consumed->multipliedBy(BigRational::of(1)->minus($at)))->isLessThan($safety)) {
                if (null === $quantity || !$quantity->isPositive()) {
                    return new SupplyPlan($material, $need, $wilson, $quantity, [], [], 'le stock passerait sous le stock de sécurité : saisissez la quantité commandée à chaque livraison (le modèle de Wilson n’en donne pas sans prix ni taux de possession).');
                }
                $hit = $stock->isLessThanOrEqualTo($safety) || $consumed->isZero() ? $at : $at->plus($stock->minus($safety)->dividedBy($consumed));
                $before = $stock->minus($consumed->multipliedBy($hit->minus($at)));
                $day = BudgetRounding::day($hit->multipliedBy($days));
                $on = $start->modify('+'.($day - 1).' day');
                $deliveries[] = new Delivery($on->modify('-'.$material->delay.' day'), $on, $quantity, BudgetRounding::hundredths($before));
                if (\count($deliveries) > self::MAX_DELIVERIES) {
                    return new SupplyPlan($material, $need, $wilson, $quantity, [], [], 'la quantité commandée est trop faible devant la consommation : plus de 400 livraisons.');
                }
                $stock = $before->plus($quantity);
                $at = $hit;
                $delivered = $delivered->plus($quantity);
                ++$count;
            }
            $stock = $stock->minus($consumed->multipliedBy(BigRational::of(1)->minus($at)));
            $rows[] = new SupplyMonth(BudgetRounding::hundredths($opening), $count, $delivered, $need->needs[$m], BudgetRounding::hundredths($stock), BudgetRounding::times($delivered, $material->price));
        }

        return new SupplyPlan($material, $need, $wilson, $quantity, $rows, $deliveries, null);
    }

    private static function wilson(BudgetMaterial $material, BigDecimal $needs, int $months): ?WilsonResult
    {
        if (!$needs->isPositive() || !$material->price->isPositive() || !$material->holdingRate->isPositive()) {
            return null;
        }
        $yearly = BigRational::of($needs)->multipliedBy(12)->dividedBy($months);
        $price = BigRational::ofFraction($material->price->cents, 100);
        $order = BigRational::ofFraction($material->orderCost->cents, 100);
        $rate = BigRational::of($material->holdingRate)->dividedBy(100);
        $quantity = BudgetRounding::squareRootHundredths($yearly->multipliedBy(2)->multipliedBy($order)->dividedBy($price->multipliedBy($rate)));
        if (!$quantity->isPositive()) {
            return null;
        }
        $orders = BudgetRounding::hundredths($yearly->dividedBy($quantity));
        if (!$orders->isPositive()) {
            return null;
        }
        $period = BudgetRounding::hundredths(BigRational::of(360)->dividedBy($orders));

        return new WilsonResult(
            $yearly,
            $quantity,
            $orders,
            $period,
            BudgetRounding::times($orders, $material->orderCost),
            BudgetRounding::cents($quantity->dividedBy(2, 3)->multipliedBy($price)->multipliedBy($rate)),
        );
    }
}
