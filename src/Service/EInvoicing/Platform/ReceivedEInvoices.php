<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\Dossier\Dossier;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\Shared\Money;

/**
 * The invoices the simulated platform made available to a dossier (lot 6, step 6.3g), for Pièces › Factures
 * électroniques › Reçues: each with its supplier, its total including tax and its latest status, the newest
 * received first. A fixed number of queries; the latest status is the last posted, a 212 never being one here.
 */
final readonly class ReceivedEInvoices
{
    public function __construct(
        private EInvoiceRepository $einvoices,
        private EInvoiceStatusRepository $statuses,
    ) {
    }

    /** @return list<ReceivedEInvoiceRow> newest received first */
    public function rows(Dossier $dossier): array
    {
        $byInvoice = [];
        foreach ($this->statuses->findOfDossier($dossier) as $status) {
            $byInvoice[(int) $status->getEinvoice()->getId()][] = $status;
        }
        $rows = [];
        foreach ($this->einvoices->findReceivedOf($dossier) as $einvoice) {
            $invoice = CiiInvoiceReader::read($einvoice->getXml());
            $statuses = $byInvoice[(int) $einvoice->getId()] ?? [];
            $rows[] = new ReceivedEInvoiceRow(
                $einvoice,
                $einvoice->getDocument()?->getThirdParty()?->getName() ?? $invoice->seller->name,
                $invoice->totals->grandTotal ?? Money::zero(),
                [] === $statuses ? null : $statuses[\count($statuses) - 1],
            );
        }

        return array_reverse($rows);
    }
}
