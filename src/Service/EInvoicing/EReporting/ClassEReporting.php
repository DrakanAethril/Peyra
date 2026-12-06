<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Enum\EInvoicing\EReportingKind;
use App\Service\Dossier\ClassDossierRow;
use App\Service\Dossier\DossierContext;

/**
 * Classe › Déclarations' e-reporting column (lot 6, step 6.3i): for each dossier of the class the caller may read
 * (DossierVoter::VIEW and TAX_READ are the caller's to ask), its calendars of transactions and payments at the
 * dossier's date, counted - each read inside its dossier, through EReportingFilings.
 */
final readonly class ClassEReporting
{
    public function __construct(private EReportingFilings $filings, private DossierContext $context)
    {
    }

    /**
     * @param list<ClassDossierRow> $rows
     *
     * @return list<ClassEReportingRow>
     */
    public function of(array $rows): array
    {
        return array_map(fn (ClassDossierRow $row): ClassEReportingRow => $this->context->within($row->dossier, fn (): ClassEReportingRow => ClassEReportingRow::of(
            $row,
            $this->filings->entryDay($row->dossier),
            array_map(fn (EReportingKind $kind): array => $this->filings->calendar($row->dossier, $kind), EReportingKind::cases()),
        )), $rows);
    }
}
