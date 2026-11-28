<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The partial-cost method (lot 5, step 5.2b), a pure function that writes out each step - the
 * tool computes and shows the computation:
 *
 * 1. per product: chiffre d'affaires (units sold × price), variable cost (each element: its
 *    quantity per unit × units sold × its cost - stocks valued at variable cost), marge sur coût
 *    variable and its rate, the specific fixed charges and the marge sur coût spécifique;
 * 2. the compte de résultat différentiel: the totals, the fixed charges of the period (of which
 *    specific, the rest common), the result = marge sur coût variable − fixed charges;
 * 3. the seuil de rentabilité = fixed charges × chiffre d'affaires ÷ marge sur coût variable (the
 *    fixed charges ÷ the rate, without rounding the rate), in quantity per product at the products'
 *    mix (units sold × fixed ÷ margin); the point mort, the day of the period the sales reach it
 *    when they come in evenly (days of the period × fixed ÷ margin); marge de sécurité = chiffre
 *    d'affaires − seuil, indice = marge ÷ chiffre d'affaires; levier opérationnel = marge sur coût
 *    variable ÷ result;
 * 4. the rational imputation of each centre with a normal activity: coefficient = actual ÷
 *    normal, fixed charges imputed = fixed × coefficient, the difference of imputation, the cost of
 *    the unit of work.
 *
 * Each rounding is CostRounding's. A study that cannot be calculated throws CostStudyRefused.
 */
final class PartialCosts
{
    public static function compute(PartialCostInput $input): PartialCostResult
    {
        $days = (int) $input->start->diff($input->end)->days + 1;

        $products = [];
        foreach ($input->products as $product) {
            $products[] = self::product($product);
        }
        $sales = Money::sum(array_map(static fn (PartialProductCosts $costs): Money => $costs->sales, $products));
        $variable = Money::sum(array_map(static fn (PartialProductCosts $costs): Money => $costs->variable, $products));
        $margin = $sales->minus($variable);
        $fixedTotal = Money::sum(array_map(static fn (CostLine $line): Money => $line->amount, $input->fixed));
        $specific = Money::sum(array_map(static fn (PartialProduct $product): Money => $product->specific, $input->products));
        if ($specific->compareTo($fixedTotal) > 0) {
            throw new CostStudyRefused(\sprintf('Les charges fixes spécifiques des produits (%s) dépassent les charges fixes de la période (%s) : elles en sont une part.', FrenchFormat::amount($specific), FrenchFormat::amount($fixedTotal)));
        }
        $result = $margin->minus($fixedTotal);

        $threshold = $thresholdDays = $pointMort = $safety = $safetyIndex = null;
        if ($margin->isPositive()) {
            $share = BigRational::of($fixedTotal->cents)->dividedBy($margin->cents);
            $threshold = CostRounding::cents(BigRational::of($sales->toDecimal())->multipliedBy($share));
            $exactDays = $share->multipliedBy($days);
            $thresholdDays = CostRounding::hundredths($exactDays);
            if (!$exactDays->isGreaterThan($days)) {
                $pointMort = $input->start->modify(\sprintf('+%d days', max(1, CostRounding::wholeUnitsUp($exactDays)) - 1));
            }
            $safety = $sales->minus($threshold);
            $safetyIndex = CostRounding::hundredths(BigRational::of($safety->cents)->dividedBy($sales->cents)->multipliedBy(100));
            $products = array_map(static fn (PartialProductCosts $costs): PartialProductCosts => new PartialProductCosts(
                $costs->product,
                $costs->lines,
                $costs->sales,
                $costs->variable,
                $costs->margin,
                $costs->rate,
                $costs->specificMargin,
                CostRounding::hundredths($share->multipliedBy($costs->product->sold)),
                CostRounding::wholeUnitsUp($share->multipliedBy($costs->product->sold)),
            ), $products);
        }

        return new PartialCostResult(
            $input->start,
            $input->end,
            $days,
            $products,
            $sales,
            $variable,
            $margin,
            $sales->isPositive() ? self::rate($margin, $sales) : null,
            $input->fixed,
            $fixedTotal,
            $specific,
            $fixedTotal->minus($specific),
            $result,
            $threshold,
            $thresholdDays,
            $pointMort,
            $safety,
            $safetyIndex,
            $result->isPositive() ? CostRounding::hundredths(BigRational::of($margin->cents)->dividedBy($result->cents)) : null,
            self::rational($input->centres),
        );
    }

    private static function product(PartialProduct $product): PartialProductCosts
    {
        $code = $product->code;
        $sold = FrenchFormat::number($product->sold);
        $sales = CostRounding::times($product->sold, $product->price);
        $lines = [new CostLine('', 'Chiffre d’affaires', $product->sold, $product->price, $sales, 'quantité vendue × prix de vente')];
        $elements = [];
        foreach ($product->elements as $element) {
            $quantity = $element->perUnit->multipliedBy($product->sold);
            $amount = CostRounding::times($quantity, $element->unitCost);
            $elements[] = $amount;
            $lines[] = new CostLine('partial.'.$code.'.var.'.$element->key, $element->label, $quantity, $element->unitCost, $amount, \sprintf('%s par unité × %s vendues ; %s', FrenchFormat::number($element->perUnit), $sold, $element->source));
        }
        $variable = Money::sum($elements);
        $lines[] = new CostLine('partial.'.$code.'.variable', 'Coût variable', $product->sold, CostRounding::per($variable, $product->sold), $variable, 'somme des éléments variables ; coût unitaire = total ÷ quantité vendue', true);
        $margin = $sales->minus($variable);
        $lines[] = new CostLine('partial.'.$code.'.margin', 'Marge sur coût variable', $product->sold, CostRounding::per($margin, $product->sold), $margin, 'chiffre d’affaires − coût variable ; unitaire = marge ÷ quantité vendue', true);
        $lines[] = new CostLine('', 'Charges fixes spécifiques', null, null, $product->specific, 'hypothèse de l’étude, prise dans les charges fixes de la période');
        $specificMargin = $margin->minus($product->specific);
        $lines[] = new CostLine('partial.'.$code.'.specific_margin', 'Marge sur coût spécifique', null, null, $specificMargin, 'marge sur coût variable − charges fixes spécifiques', true);

        return new PartialProductCosts($product, $lines, $sales, $variable, $margin, $sales->isPositive() ? self::rate($margin, $sales) : null, $specificMargin, null, null);
    }

    private static function rate(Money $part, Money $whole): BigDecimal
    {
        return CostRounding::hundredths(BigRational::of($part->cents)->dividedBy($whole->cents)->multipliedBy(100));
    }

    /**
     * @param list<CentreSplit> $centres
     *
     * @return list<RationalRow>
     */
    private static function rational(array $centres): array
    {
        $rows = [];
        foreach ($centres as $split) {
            $actual = $split->centre->quantity;
            $normal = $split->normal;
            if (null === $actual || null === $normal || !$normal->isPositive()) {
                continue;
            }
            $coefficient = BigRational::of($actual)->dividedBy($normal);
            $imputedFixed = CostRounding::cents(BigRational::of($split->fixed->toDecimal())->multipliedBy($coefficient));
            $imputed = $split->variable->plus($imputedFixed);
            $rows[] = new RationalRow(
                $split,
                $actual,
                $normal,
                CostRounding::coefficient($coefficient),
                $imputedFixed,
                $imputedFixed->minus($split->fixed),
                $imputed,
                CostRounding::per($imputed, $actual),
            );
        }

        return $rows;
    }
}
