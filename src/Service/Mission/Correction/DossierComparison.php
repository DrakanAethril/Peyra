<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * A student's dossier compared with the answer key of the mission it plays (step 2.11a): the
 * entries' gaps, the pièces' findings and gaps, whether it was read at the « Rendu » point (else as
 * it stands now), and the student's entries the comparison read, by id, for the screen to show
 * what was entered against what was expected.
 *
 * @phpstan-import-type EntryRow from \App\Service\Mission\AnswerKey\AnswerKeyReading
 */
final readonly class DossierComparison
{
    /** @param array<int, EntryRow> $submittedEntries */
    public function __construct(
        public EntryComparison $entries,
        public PieceComparison $pieces,
        public bool $submitted,
        public array $submittedEntries,
    ) {
    }

    /** Nothing to say: no gap on the entries nor on the pièces, and every error to find was found. */
    public function isClean(): bool
    {
        return [] === $this->entries->gaps && [] === $this->pieces->gaps && $this->pieces->spotted() === $this->pieces->toFind();
    }
}
