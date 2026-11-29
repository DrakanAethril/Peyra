<?php

declare(strict_types=1);

namespace App\Service\Tax\Portal;

use App\Entity\Tax\VatFiling;
use App\Repository\Tax\VatFilingRepository;
use App\Service\Dossier\ClassDossierRow;
use App\Service\Dossier\DossierContext;

/**
 * Classe › Déclarations (step 3.2): the VAT returns the class's dossiers filed on the simulated tax
 * portal, read across the dossiers the caller may see (DossierVoter::VIEW is the caller's to ask), in
 * one query, by dossier.
 */
final readonly class ClassVatFilings
{
    public function __construct(private VatFilingRepository $filings, private DossierContext $context)
    {
    }

    /**
     * @param list<ClassDossierRow> $rows the dossiers the person may see
     *
     * @return list<array{row: ClassDossierRow, filings: list<VatFiling>}>
     */
    public function of(array $rows): array
    {
        $dossiers = array_map(static fn (ClassDossierRow $row) => $row->dossier, $rows);
        $byDossier = [];
        foreach ([] === $dossiers ? [] : $this->context->across($dossiers, fn (): array => $this->filings->findOfDossiers($dossiers)) as $filing) {
            $byDossier[(int) $filing->getDossier()->getId()][] = $filing;
        }

        return array_map(static fn (ClassDossierRow $row): array => ['row' => $row, 'filings' => $byDossier[(int) $row->dossier->getId()] ?? []], $rows);
    }
}
