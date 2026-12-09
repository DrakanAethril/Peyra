<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Service\Dossier\Build\Format\BuildDocumentReader;
use App\Service\Dossier\Build\Format\BuildFault;

/**
 * The validator of a chunk of `peyra-dossier/1` (conception § 17.4): pure, it reads the document and the snapshot of
 * BuildReferences - the construction's accepted chunks among it - and answers accepted or refused, before anything is
 * written. The families are played in order and the chunk is refused whole at its first fault: the shape (the
 * document reader), the order and the perimeter (BuildOrderRules), the references and the codes' uniqueness
 * (BuildIndex, BuildReferenceRules), the fictitious identifiers (BuildFictionRules), the accounting coherence and the
 * doors played at blank (BuildAccountingRules, which also previews what Peyra computes), the payroll replayed in memory
 * by the payroll engine (BuildPayrollRules, whose social debts the opening carries and whose nets the preview shows), the
 * missions (BuildMissionRules).
 */
final class BuildValidator
{
    /** @param mixed $document the JSON text the connector received, or its decoded data */
    public function validate(mixed $document, BuildReferences $references): BuildValidation
    {
        try {
            $read = \is_string($document) ? BuildDocumentReader::read($document) : BuildDocumentReader::fromData($document);
            $index = BuildIndex::of($references->accepted, $references);
            BuildOrderRules::check($read, $index, $references);
            $index->absorb($read, $references);
            BuildReferenceRules::check($read, $index, $references);
            BuildFictionRules::check($read, $references);
            $payroll = BuildPayrollRules::check($read, $references);
            $preview = BuildAccountingRules::check($read, $index, $references, $payroll->openingDebts);
            if (null !== $payroll->fault) {
                throw $payroll->fault;
            }
            BuildMissionRules::check($read, $index, $references, $payroll);
            $preview = $preview->withPayslips($payroll->payslips);
        } catch (BuildFault $fault) {
            return BuildValidation::refused(BuildRefusal::of($fault, BuildRefusal::label($document)));
        }

        return BuildValidation::accepted($read, $preview);
    }

    /**
     * Whether the copy a construction would prolong (`$references->base`) can be: the perimeter, then its codes, its
     * company's doors at blank and its payroll's fiches, as each family plays it. Null when it can.
     */
    public function prolongation(BuildReferences $references): ?BuildRefusal
    {
        $base = $references->base ?? throw new \LogicException('A base to prolong.');
        try {
            BuildOrderRules::prolongation($base, $references);
            $index = BuildIndex::of([], $references);
            BuildAccountingRules::prolongation($base, $index, $references);
            BuildPayrollRules::prolongation($base, $references);
        } catch (BuildFault $fault) {
            return BuildRefusal::of($fault, 'le modèle prolongé');
        }

        return null;
    }
}
