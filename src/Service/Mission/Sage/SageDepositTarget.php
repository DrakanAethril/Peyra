<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;

/** What a Sage export is deposited for (SageDepositVoter::DEPOSIT): a copy, on the mission given to its distribution. */
final readonly class SageDepositTarget
{
    public function __construct(
        public MissionAssignment $assignment,
        public Dossier $copy,
    ) {
    }
}
