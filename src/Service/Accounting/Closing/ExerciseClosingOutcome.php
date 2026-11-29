<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\RestorePoint;

/**
 * What an exercise's closing did (step 3.8): the drafts it validated, the restore point posed before, the
 * next exercise (opened by it or not), its à-nouveaux entry (none when the exercise carried nothing), and
 * the reversals of the inventory work - passed to the brouillard, or left to the student (null when there
 * were none to pass).
 */
final readonly class ExerciseClosingOutcome
{
    public function __construct(
        public int $validated,
        public RestorePoint $point,
        public Exercise $next,
        public bool $nextOpened,
        public ?Entry $opening,
        public ?bool $reversalsPosted,
    ) {
    }
}
