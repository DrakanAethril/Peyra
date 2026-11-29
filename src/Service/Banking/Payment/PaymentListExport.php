<?php

declare(strict_types=1);

namespace App\Service\Banking\Payment;

use App\Entity\Banking\Payment;
use App\Entity\Banking\PaymentAllocation;
use App\Enum\Banking\PaymentDirection;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;

/** Encaissements or Décaissements for the spreadsheet (step 5.7): the payments of the filter, as the list shows them. */
final class PaymentListExport
{
    /** @param list<Payment> $payments */
    public static function table(PaymentDirection $direction, array $payments): ExportTable
    {
        $receipt = PaymentDirection::Receipt === $direction;
        $table = new ExportTable($receipt ? 'Encaissements' : 'Décaissements', [
            new Column('Date', ColumnKind::Day), new Column('Référence', ColumnKind::Code, 16), new Column($receipt ? 'Client' : 'Fournisseur', width: 30), new Column('Mode', width: 14),
            new Column('Journal', ColumnKind::Code, 8), new Column('Factures', width: 30), new Column('Montant', ColumnKind::Amount), new Column('État', width: 16), new Column('Écriture', ColumnKind::Code, 16),
        ]);
        foreach ($payments as $one) {
            $entry = $one->getEntry();
            $table->add([
                $one->getPaidOn(), $one->getReference(), $one->getThirdParty()->getName(), $one->getMethod()->label(), $one->getJournal()->getCode(),
                implode(', ', array_map(static fn (PaymentAllocation $allocation): string => $allocation->getInvoice()->getDocument(), $one->getAllocations())),
                $one->getAmount(), $one->state()->label(), null === $entry ? 'À saisir' : ($entry->getNumberLabel() ?? 'Brouillard'),
            ]);
        }

        return $table;
    }
}
