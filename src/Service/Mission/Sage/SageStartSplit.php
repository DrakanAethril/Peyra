<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * The entries of a Sage export split against the student's copy (SageStartMatch): already in the
 * dossier of departure, added by the student, and the copy's entries the export does not carry.
 */
final readonly class SageStartSplit
{
    /**
     * @param list<int> $present the file's entries « déjà dans le dossier de départ », by their index in the file
     * @param list<int> $added   the file's entries the deposit writes, by their index in the file
     * @param list<int> $absent  the copy's entries « absentes de l'export », by id
     */
    public function __construct(
        public array $present,
        public array $added,
        public array $absent,
    ) {
    }
}
