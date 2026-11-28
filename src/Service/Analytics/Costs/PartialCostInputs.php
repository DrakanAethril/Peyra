<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The partial costs of a cost study drawn from its full costs (lot 5, step 5.2b), a pure function:
 *
 * - each principal centre's total after the secondary distribution is split at the variable share
 *   the study gives it (0 % until one is given: all fixed) - CentreSplit;
 * - a product's variable cost per unit is its materials at their stock's cost, its hours of direct
 *   labour at the study's hourly cost, and the units of work it takes of each centre at the
 *   variable cost of the unit; the units sold carry it;
 * - the fixed charges of the period are the fixed part of each principal centre, whole: the
 *   products studied must cover the structure, whatever share of it they used; a product's specific
 *   fixed charges, the study's hypothesis, are a part of them.
 *
 * @phpstan-type PartialHypotheses array{centres: array<string, array{variable: string, normal: string}>, products: array<string, array{specific: int}>}
 */
final class PartialCostInputs
{
    /** @param PartialHypotheses $hypotheses */
    public static function build(FullCostInput $input, FullCostResult $full, array $hypotheses, \DateTimeImmutable $start, \DateTimeImmutable $end): PartialCostInput
    {
        $splits = [];
        foreach ($full->principals() as $centre) {
            $saved = $hypotheses['centres'][$centre->code] ?? null;
            $normal = $saved['normal'] ?? '';
            $splits[$centre->code] = CentreSplit::of(
                $centre,
                $full->totals[$centre->code] ?? Money::zero(),
                BigDecimal::of('' === ($saved['variable'] ?? '') ? '0' : $saved['variable']),
                '' === $normal ? null : BigDecimal::of($normal),
            );
        }

        $products = [];
        foreach ($full->products as $costs) {
            $product = $costs->product;
            $elements = [];
            foreach ($product->materials as $material) {
                $elements[] = new VariableElement('material.'.$material->code, $material->code.' · '.$material->label, $material->perUnit, $material->unitCost, $material->source);
            }
            if ($product->hours->isPositive()) {
                $elements[] = new VariableElement('labour', 'Main-d’œuvre directe', $product->hours, $input->labourRate, 'heures par unité ; coût horaire de l’étude');
            }
            foreach ($product->units as $code => $perUnit) {
                $split = $splits[$code] ?? throw new CostStudyRefused(\sprintf('Le produit %s consomme des unités d’œuvre de %s, qui n’est pas un centre principal de l’étude.', $product->code, $code));
                $unitCost = $split->variableUnit ?? throw new CostStudyRefused(\sprintf('Le centre %s n’a pas de nombre d’unités d’œuvre.', $code));
                $elements[] = new VariableElement('centre.'.$code, 'Centre '.$split->centre->label.', part variable', $perUnit, $unitCost, \sprintf('coût variable de l’unité d’œuvre : %s ÷ %s', FrenchFormat::amount($split->variable), FrenchFormat::number($split->centre->quantity ?? BigDecimal::one())));
            }
            $products[] = new PartialProduct($product->code, $product->label, $product->sold, $product->price, $elements, Money::cents($hypotheses['products'][$product->code]['specific'] ?? 0));
        }

        $fixed = [];
        foreach ($splits as $code => $split) {
            $fixed[] = new CostLine('partial.fixed.'.$code, 'Charges fixes du centre '.$split->centre->label, null, null, $split->fixed, \sprintf('total du centre %s − part variable %s (%s, arrondie au centime)', FrenchFormat::amount($split->total), FrenchFormat::percent($split->variableRate), FrenchFormat::amount($split->variable)));
        }

        return new PartialCostInput($start, $end, $products, $fixed, array_values($splits));
    }
}
