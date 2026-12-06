<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamCandidate;

/**
 * A candidate's line of the supervision (ExamSupervision): their time and presence at the instant read,
 * whether they were written absent, whether « Démarrer » is offered, and the minutes « Rendre le temps
 * perdu » offers back with their reason (null when no resumption waits).
 */
final readonly class ExamSupervisionRow
{
    public function __construct(
        public ExamCandidate $candidate,
        public ExamTime $time,
        public ExamPresenceReading $presence,
        public bool $absent,
        public bool $startable,
        public ?int $lostMinutes,
        public ?string $lostReason,
    ) {
    }
}
