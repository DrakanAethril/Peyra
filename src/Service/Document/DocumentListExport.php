<?php

declare(strict_types=1);

namespace App\Service\Document;

use App\Entity\Document\Document;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/** Pièces › Boîte de réception for the spreadsheet (step 5.7): the pièces of the filter, as the list shows them. */
final class DocumentListExport
{
    /** @param list<Document> $documents */
    public static function table(array $documents): ExportTable
    {
        $table = new ExportTable('Pièces', [
            new Column('Nature', width: 18), new Column('Numéro', ColumnKind::Code, 18), new Column('Fichier', width: 26), new Column('Tiers', width: 30),
            new Column('Date', ColumnKind::Day), new Column('Arrivée le', ColumnKind::Day), new Column('Montant TTC', ColumnKind::Amount), new Column('État', width: 16),
        ]);
        foreach ($documents as $document) {
            $table->add([
                $document->getType()->label(), $document->getNumber(), $document->getFileName(), $document->getThirdParty()?->getName(),
                $document->getDocumentDate(), $document->getReceivedOn(), $document->getTotalIncludingTax(), $document->getState()->label(),
            ]);
        }

        return $table;
    }
}
