<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\Money;

/**
 * The dashboard's two tables for the spreadsheet (step 5.7): the indicators of the current window
 * beside the previous one, with their change and formula (an amount in euros, a delay in days, both
 * numbers in the file); and the months of the exercise.
 */
final class DashboardExports
{
    public static function indicators(DashboardReading $reading): ExportTable
    {
        $table = new ExportTable('Tableau de bord', [
            new Column('Indicateur', width: 34),
            new Column('Unité', width: 8),
            new Column((string) $reading->window?->label, ColumnKind::Number, 18),
            new Column(null === $reading->previousWindow ? 'Période précédente' : $reading->previousWindow->label, ColumnKind::Number, 18),
            new Column('Écart', ColumnKind::Number, 14),
            new Column('Écart (%)', ColumnKind::Number, 10),
            new Column('Calcul', width: 90),
        ]);
        foreach ($reading->current as $indicator) {
            $previous = $reading->previousOf($indicator->key);
            $change = $reading->changeOf($indicator);
            $table->add([
                $indicator->key->label(),
                $indicator->isDays() ? 'jours' : '€',
                self::cell($indicator->value),
                self::cell($previous?->value),
                self::cell($change?->difference),
                null === $change?->percent ? null : (string) $change->percent,
                $indicator->key->formula(),
            ]);
        }

        return $table;
    }

    public static function months(DashboardReading $reading): ExportTable
    {
        $table = new ExportTable('Mois de l’exercice', [
            new Column('Mois', width: 16),
            new Column('Du', ColumnKind::Day),
            new Column('Au', ColumnKind::Day),
            new Column('Chiffre d’affaires HT', ColumnKind::Amount, 18),
            new Column('Trésorerie en fin de mois', ColumnKind::Amount, 18),
        ]);
        foreach ($reading->months as $month) {
            $table->add([ucfirst($month['window']->label), $month['window']->from, $month['window']->to, $month['sales'], $month['cash']]);
        }

        return $table;
    }

    private static function cell(Money|int|null $value): Money|string|null
    {
        return \is_int($value) ? (string) $value : $value;
    }
}
