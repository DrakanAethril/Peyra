<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;

/**
 * An exam dossier at one instant (lot 6, step 6.1b): its candidate and their time (ExamLocks::of()).
 */
final readonly class ExamLock
{
    public function __construct(public ExamCandidate $candidate, public ExamTime $time)
    {
    }

    public function session(): ExamSession
    {
        return $this->candidate->getSession();
    }

    public function isCandidate(?object $user): bool
    {
        return $user instanceof User && $user === $this->candidate->getStudent();
    }
}
