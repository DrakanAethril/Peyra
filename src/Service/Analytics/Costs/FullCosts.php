<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Enum\Analytics\CostCentreRole;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * The full-cost method (lot 5, step 5.2), a pure function that writes out each step of its
 * calculation - the tool computes and shows the computation:
 *
 * 1. the primary distribution: the indirect charges each centre holds;
 * 2. the secondary distribution: each auxiliary centre gives its total at its key's rates; when
 *    auxiliaries serve each other, their totals are the solution of the reciprocal services'
 *    equations (ReciprocalServices, exact fractions); a share to an auxiliary is that total times
 *    its rate, an auxiliary then gives what its column holds - its primary charges and what it
 *    received - and its shares to the principal centres are what is left, by largest remainders,
 *    so that its column ends at zero and no cent is lost;
 * 3. each principal centre's cost of the unit of work: its total ÷ the number of units;
 * 4. per product: the purchase cost of the materials consumed (materials at their stock's cost +
 *    supply centres), the production cost (+ direct labour + production centres), the finished
 *    product's stock (CMUP of the opening stock and the production, the production cost of the
 *    units sold), the cost price (+ distribution centres), the analytic result (sales − cost price);
 * 5. what each principal centre passed to the products studied, and what is left in it.
 *
 * Each rounding is CostRounding's. A study that cannot be calculated throws CostStudyRefused.
 */
final class FullCosts
{
    public static function compute(FullCostInput $input): FullCostResult
    {
        $centres = self::ordered($input->centres);
        $byCode = [];
        foreach ($centres as $centre) {
            $byCode[$centre->code] = $centre;
        }
        self::check($centres, $byCode);

        // 1. Primary distribution.
        $primary = array_fill_keys(array_keys($byCode), Money::zero());
        $rows = [];
        foreach ($input->charges as $charge) {
            $amounts = [];
            foreach ($byCode as $code => $centre) {
                $amount = $charge->amounts[$code] ?? Money::zero();
                $amounts[$code] = $amount->isZero() ? null : $amount;
                $primary[$code] = $primary[$code]->plus($amount);
            }
            $rows[] = new DistributionRow($charge->label, null === $charge->account ? 'opération analytique de l’axe' : 'compte '.$charge->account, $amounts, Money::sum(array_filter($amounts)), 'charge');
        }
        $rows[] = new DistributionRow('Total de la répartition primaire', 'somme des charges indirectes de chaque centre', $primary, Money::sum($primary), 'subtotal');

        // 2. Secondary distribution.
        $auxiliaries = array_filter($byCode, static fn (CostCentre $centre): bool => !$centre->role->isPrincipal());
        $exact = ReciprocalServices::solve(
            array_map(static fn (string $code): BigRational => BigRational::of($primary[$code]->toDecimal()), array_combine(array_keys($auxiliaries), array_keys($auxiliaries))),
            array_map(static fn (CostCentre $centre): array => $centre->key, $auxiliaries),
        );
        $solutions = array_map(static fn (BigRational $total): Money => CostRounding::cents($total), $exact);
        /** @var array<string, array<string, Money>> $toAuxiliaries by giver, by auxiliary receiver */
        $toAuxiliaries = [];
        $received = array_fill_keys(array_keys($auxiliaries), Money::zero());
        foreach ($auxiliaries as $giver => $centre) {
            foreach ($centre->key as $receiver => $rate) {
                if (isset($auxiliaries[$receiver])) {
                    $share = CostRounding::cents($exact[$giver]->multipliedBy($rate)->dividedBy(100));
                    $toAuxiliaries[$giver][$receiver] = $share;
                    $received[$receiver] = $received[$receiver]->plus($share);
                }
            }
        }
        $secondary = $primary;
        $equations = [];
        $auxiliaryTotals = [];
        foreach ($auxiliaries as $giver => $centre) {
            $given = $primary[$giver]->plus($received[$giver]);
            $auxiliaryTotals[$giver] = $given;
            $amounts = array_fill_keys(array_keys($byCode), null);
            $amounts[$giver] = $given->negated();
            $principalWeights = [];
            foreach ($centre->key as $receiver => $rate) {
                if (isset($auxiliaries[$receiver])) {
                    $amounts[$receiver] = $toAuxiliaries[$giver][$receiver];
                } else {
                    $principalWeights[$receiver] = $rate;
                }
            }
            $left = $given->minus(Money::sum($toAuxiliaries[$giver] ?? []));
            foreach (CostRounding::share($left, $principalWeights) as $receiver => $share) {
                $amounts[$receiver] = $share;
            }
            foreach ($amounts as $code => $amount) {
                $secondary[$code] = $secondary[$code]->plus($amount ?? Money::zero());
            }
            $cells = [];
            foreach ($amounts as $code => $amount) {
                if (null !== $amount) {
                    $cells[$code] = $code === $giver ? 'aux.'.$giver : 'share.'.$giver.'.'.$code;
                }
            }
            $rows[] = new DistributionRow('Répartition du centre '.$centre->label, 'clé : '.self::keyText($centre, $byCode), $amounts, Money::zero(), 'given', $cells);

            $terms = [];
            foreach ($auxiliaries as $other => $otherCentre) {
                $rate = $otherCentre->key[$giver] ?? null;
                if (null !== $rate && $other !== $giver) {
                    $terms[] = FrenchFormat::percent($rate).' × '.$other;
                }
            }
            if ([] !== $terms) {
                $equations[] = $giver.' = '.FrenchFormat::amount($primary[$giver]).' + '.implode(' + ', $terms);
            }
        }
        $cells = [];
        foreach ($byCode as $code => $centre) {
            if ($centre->role->isPrincipal()) {
                $cells[$code] = 'total.'.$code;
            }
        }
        $rows[] = new DistributionRow('Total de la répartition secondaire', 'répartition primaire + prestations reçues − répartition des centres auxiliaires', $secondary, Money::sum($secondary), 'total', $cells);

        // 3. Units of work.
        $totals = [];
        $unitCosts = [];
        foreach ($byCode as $code => $centre) {
            if ($centre->role->isPrincipal()) {
                $totals[$code] = $secondary[$code];
                $unitCosts[$code] = null === $centre->quantity ? null : CostRounding::per($secondary[$code], $centre->quantity);
            }
        }

        // 4. Products.
        $products = [];
        $imputed = array_fill_keys(array_keys($totals), Money::zero());
        $consumed = array_fill_keys(array_keys($totals), BigDecimal::zero());
        foreach ($input->products as $product) {
            $products[] = self::product($product, $byCode, $unitCosts, $input->labourRate, $imputed, $consumed);
        }

        // 5. What the products studied absorbed.
        $absorption = [];
        foreach ($totals as $code => $total) {
            $absorption[] = new AbsorptionRow($byCode[$code], $total, $consumed[$code], $imputed[$code], $total->minus($imputed[$code]));
        }

        return new FullCostResult(
            $centres,
            $rows,
            $equations,
            [] === $equations ? [] : $solutions,
            $auxiliaryTotals,
            $totals,
            $unitCosts,
            $products,
            $absorption,
        );
    }

    /**
     * @param array<string, CostCentre>  $centres
     * @param array<string, Money|null>  $unitCosts
     * @param array<string, Money>       $imputed   by principal centre, added to
     * @param array<string, BigDecimal>  $consumed  by principal centre, added to
     */
    private static function product(CostProduct $product, array $centres, array $unitCosts, Money $labourRate, array &$imputed, array &$consumed): ProductCosts
    {
        $code = $product->code;
        foreach ($product->units as $centreCode => $quantity) {
            $centre = $centres[$centreCode] ?? null;
            if (null === $centre || !$centre->role->isPrincipal()) {
                throw new CostStudyRefused(\sprintf('Le produit %s consomme des unités d’œuvre de %s, qui n’est pas un centre principal de l’étude.', $code, $centreCode));
            }
            if (null === ($unitCosts[$centreCode] ?? null)) {
                throw new CostStudyRefused(\sprintf('Le produit %s consomme des unités d’œuvre du centre %s, qui n’a pas de nombre d’unités d’œuvre.', $code, $centreCode));
            }
        }
        $available = $product->openingQuantity->plus($product->produced);
        if ($product->sold->isGreaterThan($available)) {
            throw new CostStudyRefused(\sprintf('Le produit %s vend %s unités : le stock initial et la production n’en donnent que %s.', $code, FrenchFormat::number($product->sold), FrenchFormat::number($available)));
        }
        $centreLine = static function (string $id, CostCentre $centre, BigDecimal $perUnit, BigDecimal $base, string $of) use ($unitCosts, &$imputed, &$consumed): CostLine {
            $quantity = $perUnit->multipliedBy($base);
            $unit = $unitCosts[$centre->code] ?? throw new \LogicException('Checked above.');
            $amount = CostRounding::times($quantity, $unit);
            $imputed[$centre->code] = $imputed[$centre->code]->plus($amount);
            $consumed[$centre->code] = $consumed[$centre->code]->plus($quantity);

            return new CostLine($id, 'Centre '.$centre->label, $quantity, $unit, $amount, \sprintf('%s %s par unité × %s %s ; coût de l’unité d’œuvre du centre', FrenchFormat::number($perUnit), $centre->unit, FrenchFormat::number($base), $of));
        };
        $stage = static function (CostCentreRole $role, string $prefix, BigDecimal $base, string $of) use ($product, $centres, $centreLine): array {
            $lines = [];
            foreach ($product->units as $centreCode => $perUnit) {
                $centre = $centres[$centreCode];
                if ($role === $centre->role) {
                    $lines[] = $centreLine($product->code.'.'.$prefix.'.'.$centreCode, $centre, $perUnit, $base, $of);
                }
            }

            return $lines;
        };
        $produced = FrenchFormat::number($product->produced);

        $purchase = [];
        foreach ($product->materials as $material) {
            $quantity = $material->perUnit->multipliedBy($product->produced);
            $purchase[] = new CostLine($code.'.material.'.$material->code, $material->code.' · '.$material->label, $quantity, $material->unitCost, CostRounding::times($quantity, $material->unitCost), \sprintf('%s par unité × %s produites ; %s', FrenchFormat::number($material->perUnit), $produced, $material->source));
        }
        $purchase = [...$purchase, ...$stage(CostCentreRole::Supply, 'supply', $product->produced, 'produites')];
        $purchaseCost = Money::sum(array_map(static fn (CostLine $line): Money => $line->amount, $purchase));
        $purchase[] = new CostLine($code.'.purchase', 'Coût d’achat des matières consommées', null, null, $purchaseCost, 'matières au coût du stock + centres d’approvisionnement', true);

        $hours = $product->hours->multipliedBy($product->produced);
        $production = [
            new CostLine($code.'.materials', 'Matières consommées', null, null, $purchaseCost, 'coût d’achat des matières consommées'),
            new CostLine($code.'.labour', 'Main-d’œuvre directe', $hours, $labourRate, CostRounding::times($hours, $labourRate), \sprintf('%s h par unité × %s produites ; coût horaire de l’étude', FrenchFormat::number($product->hours), $produced)),
            ...$stage(CostCentreRole::Production, 'centre', $product->produced, 'produites'),
        ];
        $productionCost = Money::sum(array_map(static fn (CostLine $line): Money => $line->amount, $production));
        $production[] = new CostLine($code.'.production', 'Coût de production', $product->produced, CostRounding::per($productionCost, $product->produced), $productionCost, 'matières + main-d’œuvre directe + centres de production ; coût unitaire = total ÷ quantité produite', true);

        $availableValue = $product->openingValue->plus($productionCost);
        $cmup = CostRounding::per($availableValue, $available);
        $soldCost = $product->sold->isEqualTo($available) ? $availableValue : CostRounding::times($product->sold, $cmup ?? Money::zero());
        $stock = [
            new CostLine($code.'.opening', 'Stock initial', $product->openingQuantity, CostRounding::per($product->openingValue, $product->openingQuantity), $product->openingValue, $product->openingSource),
            new CostLine($code.'.produced', 'Production de la période', $product->produced, CostRounding::per($productionCost, $product->produced), $productionCost, 'coût de production'),
            new CostLine($code.'.available', 'Disponible', $available, $cmup, $availableValue, 'CMUP = (stock initial + production) ÷ quantités', true),
            new CostLine($code.'.sold', 'Sorties : produits vendus', $product->sold, $cmup, $soldCost, $product->sold->isEqualTo($available) ? 'tout le stock sort : sa valeur entière' : 'quantité vendue × CMUP'),
            new CostLine($code.'.closing', 'Stock final', $available->minus($product->sold), $cmup, $availableValue->minus($soldCost), 'disponible − sorties', true),
        ];

        $costPrice = [
            new CostLine($code.'.cppv', 'Coût de production des produits vendus', $product->sold, $cmup, $soldCost, 'sorties du stock du produit fini'),
            ...$stage(CostCentreRole::Distribution, 'distribution', $product->sold, 'vendues'),
        ];
        $costPriceAmount = Money::sum(array_map(static fn (CostLine $line): Money => $line->amount, $costPrice));
        $costPrice[] = new CostLine($code.'.cost_price', 'Coût de revient', $product->sold, CostRounding::per($costPriceAmount, $product->sold), $costPriceAmount, 'coût de production des produits vendus + centres de distribution ; coût unitaire = total ÷ quantité vendue', true);

        $sales = CostRounding::times($product->sold, $product->price);
        $resultAmount = $sales->minus($costPriceAmount);
        $result = [
            new CostLine($code.'.sales', 'Chiffre d’affaires', $product->sold, $product->price, $sales, 'quantité vendue × prix de vente'),
            new CostLine('', 'Coût de revient', $product->sold, CostRounding::per($costPriceAmount, $product->sold), $costPriceAmount, 'tableau du coût de revient'),
            new CostLine($code.'.result', 'Résultat analytique', $product->sold, CostRounding::per($resultAmount, $product->sold), $resultAmount, 'chiffre d’affaires − coût de revient', true),
        ];

        return new ProductCosts($product, $purchase, $production, $stock, $costPrice, $result);
    }

    /**
     * @param list<CostCentre> $centres
     *
     * @return list<CostCentre> auxiliaries first, then supply, production, distribution, each in the order given
     */
    private static function ordered(array $centres): array
    {
        $indexed = [];
        foreach ($centres as $index => $centre) {
            $indexed[] = [$centre->role->rank(), $index, $centre];
        }
        usort($indexed, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $item): CostCentre => $item[2], $indexed);
    }

    /**
     * @param list<CostCentre>          $centres
     * @param array<string, CostCentre> $byCode
     */
    private static function check(array $centres, array $byCode): void
    {
        if (\count($byCode) !== \count($centres)) {
            throw new CostStudyRefused('Un centre est nommé deux fois.');
        }
        foreach ($centres as $centre) {
            if ($centre->role->isPrincipal()) {
                continue;
            }
            $total = BigDecimal::zero();
            $principal = false;
            foreach ($centre->key as $receiver => $rate) {
                if ($receiver === $centre->code) {
                    throw new CostStudyRefused(\sprintf('Le centre %s ne se répartit pas sur lui-même.', $centre->code));
                }
                $target = $byCode[$receiver] ?? throw new CostStudyRefused(\sprintf('La clé du centre %s nomme %s, qui n’est pas un centre de l’étude.', $centre->code, $receiver));
                $principal = $principal || $target->role->isPrincipal();
                $total = $total->plus($rate);
            }
            if (!$total->isEqualTo(100)) {
                throw new CostStudyRefused(\sprintf('La clé du centre auxiliaire %s fait %s : elle répartit 100 %% de ses charges.', $centre->code, FrenchFormat::percent($total)));
            }
            if (!$principal) {
                throw new CostStudyRefused(\sprintf('Le centre %s ne donne rien aux centres principaux : nommez au moins un centre principal dans sa clé.', $centre->code));
            }
        }
    }

    /** @param array<string, CostCentre> $byCode */
    private static function keyText(CostCentre $centre, array $byCode): string
    {
        $parts = [];
        foreach ($centre->key as $receiver => $rate) {
            $parts[] = ($byCode[$receiver]->label ?? $receiver).' '.FrenchFormat::percent($rate);
        }

        return implode(' · ', $parts);
    }
}
