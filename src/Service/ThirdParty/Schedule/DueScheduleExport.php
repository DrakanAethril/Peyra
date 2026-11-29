<?php

declare(strict_types=1);

namespace App\Service\ThirdParty\Schedule;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/** The échéancier for the spreadsheet (step 5.7): every open line shown, earliest due first, its delay in days a number. */
final class DueScheduleExport
{
    /** @param list<DueItem> $items */
    public static function table(DueScheduleReport $report, array $items): ExportTable
    {
        $table = new ExportTable('Échéancier '.$report->kind->label(), [
            new Column('Échéance', ColumnKind::Day), new Column('Tiers', ColumnKind::Code), new Column('Nom', width: 30), new Column('Date', ColumnKind::Day),
            new Column('Pièce', ColumnKind::Code), new Column('Libellé', width: 34), new Column('Montant', ColumnKind::Amount), new Column('Reste dû', ColumnKind::Amount),
            new Column('Retard (jours)', ColumnKind::Number), new Column('Ancienneté', width: 18),
        ]);
        foreach ($items as $item) {
            $entry = $item->line->getEntry();
            $table->add([
                $item->dueOn, $item->thirdParty->getCode(), $item->thirdParty->getName(), $entry->getEntryDate(), $entry->getDocument(), $item->line->getLabel(),
                $item->lineAmount, $item->open, (string) $item->daysLate, $item->band->label(),
            ]);
        }

        return $table;
    }
}
