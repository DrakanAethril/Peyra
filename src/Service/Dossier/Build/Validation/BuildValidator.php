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
 * doors played at blank (BuildAccountingRules, which also previews what Peyra computes). Step 10.4b adds the payroll and
 * the missions.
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
            $preview = BuildAccountingRules::check($read, $index, $references);
        } catch (BuildFault $fault) {
            return BuildValidation::refused(BuildRefusal::of($fault, BuildRefusal::label($document)));
        }

        return BuildValidation::accepted($read, $preview);
    }
}
