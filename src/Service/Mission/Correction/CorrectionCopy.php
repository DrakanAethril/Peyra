<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssessment;
use App\Enum\Mission\PositioningLevel;

/**
 * One copy of the compared correction (step 2.11b): its dossier and holder, its comparison (null
 * without an answer key), the level the tool proposes, what the teacher decided, and its gaps in
 * words, each with the signature that makes two students' gaps the same error.
 */
final readonly class CorrectionCopy
{
    /** @param list<array{signature: string, text: string}> $gaps */
    public function __construct(
        public Dossier $dossier,
        public string $name,
        public ?DossierComparison $comparison,
        public ?PositioningLevel $proposal,
        public ?MissionAssessment $assessment,
        public array $gaps,
    ) {
    }

    public function gapCount(): int
    {
        return \count($this->gaps);
    }
}
