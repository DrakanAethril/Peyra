<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Exam\ExamSessionState;

/**
 * Where a session stands, a pure reading of its facts (lot 6, step 6.1a): closed; else suspended while a
 * suspension holds it; else finished once every candidate's end is written (step 6.1b); else under way
 * once a candidate has started; else in preparation while copies are
 * still being made; else ready. A failed copy does not hold the others back: the session is ready for
 * them, the failed line says « Relancer ».
 */
final class ExamSessionStatus
{
    public static function of(bool $closed, bool $suspended, int $started, int $pendingCopies, int $candidates = 0, int $settled = 0): ExamSessionState
    {
        return match (true) {
            $closed => ExamSessionState::Closed,
            $suspended => ExamSessionState::Suspended,
            $candidates > 0 && $settled >= $candidates => ExamSessionState::Finished,
            $started > 0 => ExamSessionState::Running,
            $pendingCopies > 0 => ExamSessionState::Preparing,
            default => ExamSessionState::Ready,
        };
    }
}
