<?php

declare(strict_types=1);

namespace App\Service\Sales;

use App\Entity\Sales\SalesDocument;
use App\Enum\Sales\SalesDocumentType;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/** A list of commercial documents (quotes, orders, invoices… of either side) for the spreadsheet (step 5.7), as the screen lists them. */
final class SalesDocumentListExport
{
    /** @param list<SalesDocument> $documents */
    public static function table(SalesDocumentType $type, array $documents): ExportTable
    {
        $table = new ExportTable($type->plural(), [
            new Column('Numéro', ColumnKind::Code, 16), new Column('Date', ColumnKind::Day), new Column($type->partyLabel(), width: 30), new Column('Référence', width: 18),
            new Column('Origine', ColumnKind::Code, 16), new Column('Total HT', ColumnKind::Amount), new Column('Total TTC', ColumnKind::Amount), new Column('État', width: 14),
        ]);
        foreach ($documents as $document) {
            $totals = $document->getTotals();
            $table->add([
                $document->getNumber() ?? 'Brouillon', $document->getDate(), $document->getCustomer()->getName(), $document->getReference(),
                $document->getSource()?->getNumber(), $totals->excludingTax, $totals->includingTax, $document->getState()->label(),
            ]);
        }

        return $table;
    }
}
