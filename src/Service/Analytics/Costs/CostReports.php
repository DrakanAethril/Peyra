<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The tables of a full-cost study as spreadsheet tables (lot 5: every result exports), each with
 * its calculation or its source. `$shown` gives what a cell displays: the tool's figure, or - a
 * table « à remplir » - what the student typed (null: nothing yet).
 */
final class CostReports
{
    public const array TABLES = ['distribution', 'costs', 'results', 'absorption'];

    /** @param \Closure(string, Money): ?Money $shown */
    public static function table(string $name, FullCostResult $result, \Closure $shown): ExportTable
    {
        return match ($name) {
            'distribution' => self::distribution($result, $shown),
            'costs' => self::costs($result, $shown),
            'results' => self::results($result),
            default => self::absorption($result),
        };
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function distribution(FullCostResult $result, \Closure $shown): ExportTable
    {
        $columns = [new Column('Ligne', width: 40), new Column('Calcul ou source', width: 40)];
        foreach ($result->centres as $centre) {
            $columns[] = new Column($centre->label, ColumnKind::Amount, 16);
        }
        $columns[] = new Column('Total', ColumnKind::Amount, 16);
        $table = new ExportTable('Répartition des charges indirectes', $columns);
        foreach ($result->distribution as $row) {
            $cells = [$row->label, $row->source];
            foreach ($result->centres as $centre) {
                $amount = $row->amounts[$centre->code] ?? null;
                $cell = $row->cells[$centre->code] ?? null;
                $cells[] = null === $amount ? null : (null === $cell ? $amount : $shown($cell, $amount));
            }
            $cells[] = $row->total;
            $table->add($cells);
        }
        $units = ['Unité d’œuvre', 'nature choisie pour le centre'];
        $numbers = ['Nombre d’unités d’œuvre', 'hypothèse de l’étude'];
        $costs = ['Coût de l’unité d’œuvre', 'total de la répartition secondaire ÷ nombre d’unités d’œuvre'];
        foreach ($result->centres as $centre) {
            $cost = $result->unitCosts[$centre->code] ?? null;
            $units[] = $centre->role->isPrincipal() ? $centre->unit : null;
            $numbers[] = null === $centre->quantity ? null : FrenchFormat::number($centre->quantity);
            $costs[] = null === $cost ? null : $shown('uo.'.$centre->code, $cost);
        }
        foreach ([$units, $numbers, $costs] as $cells) {
            $cells[] = null;
            $table->add($cells);
        }
        foreach ($result->equations as $equation) {
            $table->add(['Prestations réciproques', $equation, ...array_fill(0, \count($result->centres) + 1, null)]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function costs(FullCostResult $result, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Coûts des produits', [
            new Column('Produit', ColumnKind::Code),
            new Column('Tableau', width: 32),
            new Column('Ligne', width: 40),
            new Column('Quantité', width: 12),
            new Column('Coût unitaire', ColumnKind::Amount, 14),
            new Column('Montant', ColumnKind::Amount, 16),
            new Column('Calcul ou source', width: 60),
        ]);
        foreach ($result->products as $costs) {
            foreach ($costs->tables() as $title => $lines) {
                foreach ($lines as $line) {
                    $unit = null === $line->unit ? null : ($line->total && '' !== $line->id ? $shown($line->id.'.unit', $line->unit) : $line->unit);
                    $table->add([
                        $costs->product->code,
                        $title,
                        $line->label,
                        null === $line->quantity ? null : FrenchFormat::number($line->quantity),
                        $unit,
                        '' === $line->id ? $line->amount : $shown($line->id, $line->amount),
                        $line->formula,
                    ]);
                }
            }
        }

        return $table;
    }

    private static function results(FullCostResult $result): ExportTable
    {
        $table = new ExportTable('Résultats analytiques', [
            new Column('Produit', ColumnKind::Code),
            new Column('Désignation', width: 40),
            new Column('Chiffre d’affaires', ColumnKind::Amount, 16),
            new Column('Coût de revient', ColumnKind::Amount, 16),
            new Column('Résultat analytique', ColumnKind::Amount, 16),
        ]);
        foreach ($result->products as $costs) {
            $table->add([$costs->product->code, $costs->product->label, $costs->salesLine()->amount, $costs->costPriceLine()->amount, $costs->resultLine()->amount]);
        }
        $table->add(['', 'Total des produits étudiés', $result->totalSales(), $result->totalCostPrice(), $result->totalResult()]);

        return $table;
    }

    private static function absorption(FullCostResult $result): ExportTable
    {
        $table = new ExportTable('Imputation des centres', [
            new Column('Centre', width: 32),
            new Column('Total du centre', ColumnKind::Amount, 16),
            new Column('Unités d’œuvre consommées', width: 16),
            new Column('Imputé aux produits étudiés', ColumnKind::Amount, 16),
            new Column('Reste dans le centre', ColumnKind::Amount, 16),
        ]);
        foreach ($result->absorption as $row) {
            $table->add([$row->centre->label, $row->total, FrenchFormat::number($row->units), $row->imputed, $row->left]);
        }

        return $table;
    }
}
