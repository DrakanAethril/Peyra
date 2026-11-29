<?php

declare(strict_types=1);

namespace App\Service\ThirdParty;

use App\Entity\ThirdParty\ThirdParty;
use App\Service\Accounting\Ledger\Totals;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\Money;

/**
 * Ventes › Clients and Achats › Fournisseurs for the spreadsheet (step 5.7): every third party of the
 * search, its terms, its outstanding amount at the dossier's date (debit minus credit) and what of it
 * is overdue. The third parties' CSV of Paramètres comptables stays their import format.
 */
final class ThirdPartyListExport
{
    /**
     * @param list<ThirdParty>   $parties
     * @param array<int, Totals> $outstanding by third party id
     * @param array<int, Money>  $overdue     by third party id
     */
    public static function table(string $name, array $parties, array $outstanding, array $overdue): ExportTable
    {
        $table = new ExportTable($name, [
            new Column('Code', ColumnKind::Code), new Column('Auxiliaire', ColumnKind::Code), new Column('Nom', width: 32), new Column('Ville', width: 20),
            new Column('Conditions', width: 24), new Column('Mode de règlement', width: 18), new Column('Encours (débit − crédit)', ColumnKind::Amount, 18), new Column('Échu', ColumnKind::Amount),
        ]);
        foreach ($parties as $one) {
            $id = (int) $one->getId();
            $table->add([
                $one->getCode(), $one->getAuxiliaryCode(), $one->getName(), $one->getCity(), $one->getPaymentTerms()->label(), $one->getPaymentMethod()->label(),
                ($outstanding[$id] ?? Totals::zero())->balance(), $overdue[$id] ?? Money::zero(),
            ]);
        }

        return $table;
    }
}
