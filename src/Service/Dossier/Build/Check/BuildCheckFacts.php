<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Check;

/**
 * What a construction's documents tell its automatic check (DossierBuildCheck): the scenario's end state - what is left
 * undone on purpose -, the payslips a mission makes wrong on purpose, the missions installed.
 */
final readonly class BuildCheckFacts
{
    /**
     * @param list<string>          $vatLeft   the months whose return is left to the student, « 2026-02 »
     * @param array<string, string> $intended  « 2026-02|S002 » => the mission's key
     * @param array<string, int>    $missions  the missions installed, id by key
     */
    public function __construct(
        public ?\DateTimeImmutable $brouillardFrom,
        public array $vatLeft,
        public ?\DateTimeImmutable $unreconciledFrom,
        public array $intended,
        public array $missions,
    ) {
    }
}
