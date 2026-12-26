<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\Dossier\Dossier;
use App\Enum\EInvoicing\EReportingKind;
use App\Service\Dossier\ClassDossierRow;
use App\Service\Dossier\DossierContext;

/**
 * Classe › Déclarations' e-reporting column (lot 6, step 6.3i): for each dossier of the class the caller may read
 * (DossierVoter::VIEW and TAX_READ are the caller's to ask), its calendars of transactions and payments at the
 * dossier's date, counted - read across them at once, through EReportingFilings, in the same number of queries
 * whatever the dossiers (step 15.2).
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
        $dossiers = array_map(static fn (ClassDossierRow $row): Dossier => $row->dossier, $rows);
        $read = [] === $dossiers ? [] : $this->context->across($dossiers, fn (): array => $this->filings->calendars($dossiers, EReportingKind::cases()));

        return array_map(static function (ClassDossierRow $row) use ($read): ClassEReportingRow {
            $dossier = $read[(int) $row->dossier->getId()];

            return ClassEReportingRow::of($row, $dossier['entry'], array_values($dossier['calendars']));
        }, $rows);
    }
}
