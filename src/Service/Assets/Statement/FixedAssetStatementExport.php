<?php

declare(strict_types=1);

namespace App\Service\Assets\Statement;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/**
 * The statement of fixed assets for the spreadsheet (step 5.7): one row per asset, its group's total,
 * the general total - gross values, depreciation and impairments at the opening, their movements, at
 * the end, the net book value. When the depreciation is the student's to work out (« Aucun filet »)
 * only the gross values leave, as on screen.
 */
final class FixedAssetStatementExport
{
    public static function table(FixedAssetStatement $statement, bool $calculates): ExportTable
    {
        $columns = [new Column('Groupe', width: 28), new Column('Immobilisation', ColumnKind::Code), new Column('Libellé', width: 34), new Column('Compte', ColumnKind::Code),
            new Column('Brut ouverture', ColumnKind::Amount), new Column('Augmentations', ColumnKind::Amount), new Column('Diminutions', ColumnKind::Amount), new Column('Brut clôture', ColumnKind::Amount)];
        if ($calculates) {
            array_push($columns,
                new Column('Amort. ouverture', ColumnKind::Amount), new Column('Dotations', ColumnKind::Amount), new Column('Amort. repris', ColumnKind::Amount), new Column('Amort. clôture', ColumnKind::Amount),
                new Column('Dépréc. ouverture', ColumnKind::Amount), new Column('Dépréc. dotées', ColumnKind::Amount), new Column('Dépréc. reprises', ColumnKind::Amount), new Column('Dépréc. clôture', ColumnKind::Amount),
                new Column('Valeur nette', ColumnKind::Amount));
        }
        $table = new ExportTable('État des immobilisations', $columns);
        $row = static function (string $group, StatementRow $one) use ($table, $calculates): void {
            $cells = [$group, $one->code, $one->label, $one->account, $one->grossOpening, $one->grossIncrease, $one->grossDecrease, $one->grossClosing()];
            if ($calculates) {
                array_push($cells, $one->depreciationOpening, $one->dotations, $one->depreciationDecrease, $one->depreciationClosing(),
                    $one->impairmentOpening, $one->impairmentIncrease, $one->impairmentDecrease, $one->impairmentClosing(), $one->netClosing());
            }
            $table->add($cells);
        };
        foreach ($statement->groups as $group) {
            foreach ($group->rows as $one) {
                $row($group->label, $one);
            }
            $row($group->label, $group->total);
        }
        $row('', $statement->total);

        return $table;
    }
}
