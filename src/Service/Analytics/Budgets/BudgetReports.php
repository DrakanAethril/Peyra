<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Analytics\ForecastBasis;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The tables of a budget as spreadsheet tables (lot 5: every result exports), each with its
 * calculation. `$shown` gives what a cell displays: the tool's figure, or - a table « à remplir » -
 * what the student typed (null: nothing yet); a quantity or a ratio is a cell in hundredths.
 */
final class BudgetReports
{
    public const array FORECAST_TABLES = ['series', 'coefficients', 'forecast'];
    public const array PLAN_TABLES = ['sales', 'production', 'needs', 'wilson', 'supply', 'deliveries'];

    /** @param \Closure(string, Money): ?Money $shown */
    public static function forecast(string $name, ForecastResult $result, \Closure $shown): ExportTable
    {
        $number = self::number($shown);

        if ('series' === $name) {
            $table = new ExportTable('Série observée', [
                new Column('Rang t', width: 8),
                new Column('Période', width: 16),
                new Column('Ventes observées', width: 16),
                new Column('Moyenne mobile centrée', width: 18),
                new Column('Tendance a t + b', width: 16),
                new Column(ForecastBasis::MovingAverage === $result->basis ? 'Rapport à la moyenne mobile' : 'Rapport à la tendance', width: 18),
            ]);
            foreach ($result->rows as $row) {
                $table->add([
                    (string) $row->t,
                    $row->label,
                    FrenchFormat::number($row->observed),
                    null === $row->movingAverage ? null : $number('forecast.mm.'.$row->t, $row->movingAverage),
                    FrenchFormat::quantity($row->trend),
                    null === $row->ratio ? null : FrenchFormat::quantity(BudgetRounding::shown($row->ratio), 4),
                ]);
            }
            $table->add(['', 'a', null, null, $number('forecast.a', $result->a), '(Σty − n·t̄·ȳ) ÷ (Σt² − n·t̄²)']);
            $table->add(['', 'b', null, null, $number('forecast.b', $result->b), 'ȳ − a·t̄']);

            return $table;
        }
        if ('coefficients' === $name) {
            $table = new ExportTable('Coefficients saisonniers', [
                new Column('Saison', width: 16),
                new Column('Moyenne des rapports', width: 18),
                new Column('Coefficient corrigé', width: 18),
                new Column('Calcul', width: 50),
            ]);
            foreach ($result->coefficients as $season => $coefficient) {
                $table->add([
                    $result->seasonLabels[$season],
                    FrenchFormat::quantity(BudgetRounding::shown($result->rawCoefficients[$season]), 4),
                    $result->seasons > 1 ? $number('forecast.cs.'.$season, $coefficient) : FrenchFormat::quantity($coefficient),
                    $result->seasons > 1 ? 'moyenne × '.$result->seasons.' ÷ somme des moyennes ('.FrenchFormat::quantity(BudgetRounding::shown($result->rawSum), 4).')' : 'une saison par an : pas de saisonnalité',
                ]);
            }

            return $table;
        }

        $table = new ExportTable('Prévisions des ventes', [
            new Column('Rang t', width: 8),
            new Column('Période', width: 16),
            new Column('Tendance a t + b', width: 16),
            new Column('Coefficient', width: 12),
            new Column('Prévision', width: 16),
        ]);
        foreach ($result->forecasts as $point) {
            $table->add([(string) $point->t, $point->label, FrenchFormat::quantity($point->trend), FrenchFormat::quantity($point->coefficient), $number('forecast.f.'.$point->t, $point->forecast)]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    public static function plan(string $name, BudgetResult $result, \Closure $shown): ExportTable
    {
        $number = self::number($shown);
        $months = [];
        foreach ($result->months as $month) {
            $months[] = new Column(FrenchFormat::period($month), ColumnKind::Amount, 14);
        }
        $quantityMonths = [];
        foreach ($result->months as $month) {
            $quantityMonths[] = new Column(FrenchFormat::period($month), width: 14);
        }

        switch ($name) {
            case 'sales':
                $table = new ExportTable('Budget des ventes', [new Column('Produit', ColumnKind::Code), new Column('Ligne', width: 30), ...$months, new Column('Total', ColumnKind::Amount, 16)]);
                foreach ($result->products as $plan) {
                    $code = $plan->product->code;
                    $cells = [];
                    foreach ($plan->amounts as $m => $amount) {
                        $cells[] = $shown('sales.'.$code.'.'.$m, $amount);
                    }
                    $table->add([$code, 'Ventes HT : '.FrenchFormat::number($plan->quantityTotal()).' vendus × '.FrenchFormat::amount($plan->product->price), ...$cells, $plan->salesTotal()]);
                }
                $totals = [];
                foreach ($result->salesByMonth() as $m => $total) {
                    $totals[] = $shown('sales.total.'.$m, $total);
                }
                $table->add(['', 'Total des ventes HT', ...$totals, $result->salesTotal()]);

                return $table;
            case 'production':
                $table = new ExportTable('Budget de production', [new Column('Produit', ColumnKind::Code), new Column('Ligne', width: 30), ...$quantityMonths, new Column('Total', width: 14)]);
                foreach ($result->products as $plan) {
                    $code = $plan->product->code;
                    $table->add([$code, 'Stock initial', ...array_map(static fn (BigDecimal $q): string => FrenchFormat::number($q), $plan->openings), null]);
                    $table->add([$code, 'Ventes', ...array_map(static fn (BigDecimal $q): string => FrenchFormat::number($q), $plan->product->sales), FrenchFormat::number($plan->quantityTotal())]);
                    $table->add([$code, 'Stock final voulu', ...array_map(static fn (BigDecimal $q): string => FrenchFormat::number($q), $plan->product->finalStocks), null]);
                    $cells = [];
                    foreach ($plan->production as $m => $made) {
                        $cells[] = $number('production.'.$code.'.'.$m, $made);
                    }
                    $table->add([$code, 'Production (ventes + stock final − stock initial)', ...$cells, FrenchFormat::number($plan->productionTotal())]);
                }

                return $table;
            case 'needs':
                $table = new ExportTable('Besoins en matières', [new Column('Matière', ColumnKind::Code), new Column('Désignation', width: 30), ...$quantityMonths, new Column('Total', width: 14)]);
                foreach ($result->needs as $need) {
                    $cells = [];
                    foreach ($need->needs as $m => $quantity) {
                        $cells[] = $number('need.'.$need->code.'.'.$m, $quantity);
                    }
                    $table->add([$need->code, $need->label, ...$cells, FrenchFormat::number($need->total())]);
                }

                return $table;
            case 'wilson':
                $table = new ExportTable('Modèle de Wilson', [
                    new Column('Matière', ColumnKind::Code),
                    new Column('Consommation annuelle D', width: 16),
                    new Column('Coût d’une commande Cl', ColumnKind::Amount, 14),
                    new Column('Prix unitaire p', ColumnKind::Amount, 14),
                    new Column('Taux de possession t', width: 12),
                    new Column('Quantité économique Q*', width: 16),
                    new Column('Nombre de commandes N', width: 14),
                    new Column('Période (jours)', width: 12),
                    new Column('Coût de passation', ColumnKind::Amount, 14),
                    new Column('Coût de possession', ColumnKind::Amount, 14),
                    new Column('Coût total', ColumnKind::Amount, 14),
                ]);
                foreach ($result->supplies as $plan) {
                    $material = $plan->material;
                    $wilson = $plan->wilson;
                    $table->add([
                        $material->code,
                        null === $wilson ? null : FrenchFormat::quantity(BudgetRounding::hundredths($wilson->yearly)),
                        $material->orderCost,
                        $material->price,
                        FrenchFormat::percent($material->holdingRate),
                        null === $wilson ? null : $number('wilson.'.$material->code.'.q', $wilson->quantity),
                        null === $wilson ? null : $number('wilson.'.$material->code.'.n', $wilson->orders),
                        null === $wilson ? null : FrenchFormat::quantity($wilson->period),
                        $wilson?->orderingCost,
                        $wilson?->holdingCost,
                        null === $wilson ? null : $shown('wilson.'.$material->code.'.cost', $wilson->totalCost()),
                    ]);
                }

                return $table;
            case 'supply':
                $table = new ExportTable('Budget des approvisionnements', [new Column('Matière', ColumnKind::Code), new Column('Ligne', width: 30), ...$quantityMonths, new Column('Total', width: 16)]);
                foreach ($result->supplies as $plan) {
                    $code = $plan->material->code;
                    if ([] === $plan->months) {
                        $table->add([$code, 'Non calculé : '.$plan->refusal, ...array_fill(0, \count($result->months), null), null]);
                        continue;
                    }
                    $table->add([$code, 'Stock initial', ...array_map(static fn (SupplyMonth $month): string => FrenchFormat::quantity($month->opening), $plan->months), null]);
                    $table->add([$code, 'Livraisons', ...array_map(static fn (SupplyMonth $month): string => FrenchFormat::number($month->delivered), $plan->months), null]);
                    $table->add([$code, 'Consommation', ...array_map(static fn (SupplyMonth $month): string => FrenchFormat::number($month->consumed), $plan->months), FrenchFormat::number($plan->need->total())]);
                    $closing = [];
                    $purchases = [];
                    foreach ($plan->months as $m => $month) {
                        $closing[] = $number('supply.'.$code.'.closing.'.$m, $month->closing);
                        $typed = $shown('supply.'.$code.'.purchase.'.$m, $month->purchases);
                        $purchases[] = null === $typed ? null : FrenchFormat::amount($typed);
                    }
                    $table->add([$code, 'Stock final', ...$closing, null]);
                    $table->add([$code, 'Achats HT (livraisons × '.FrenchFormat::amount($plan->material->price).')', ...$purchases, FrenchFormat::amount($plan->purchasesTotal())]);
                }

                return $table;
            default:
                $table = new ExportTable('Calendrier des livraisons', [
                    new Column('Matière', ColumnKind::Code),
                    new Column('Commande le', ColumnKind::Day),
                    new Column('Livraison le', ColumnKind::Day),
                    new Column('Quantité', width: 14),
                    new Column('Stock à la livraison', width: 16),
                ]);
                foreach ($result->supplies as $plan) {
                    foreach ($plan->deliveries as $delivery) {
                        $table->add([$plan->material->code, $delivery->orderedOn, $delivery->deliveredOn, FrenchFormat::number($delivery->quantity), FrenchFormat::quantity($delivery->stockBefore)]);
                    }
                }

                return $table;
        }
    }

    /**
     * A quantity or a ratio cell: shown as the tool's figure or the student's, to two decimals.
     *
     * @param \Closure(string, Money): ?Money $shown
     *
     * @return \Closure(string, BigDecimal): ?string
     */
    private static function number(\Closure $shown): \Closure
    {
        return static function (string $cell, BigDecimal $value) use ($shown): ?string {
            $typed = $shown($cell, Money::cents(BudgetRounding::hundredths($value)->getUnscaledValue()->toInt()));

            return null === $typed ? null : FrenchFormat::amount($typed);
        };
    }
}
