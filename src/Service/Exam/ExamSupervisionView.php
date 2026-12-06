<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Entity\Exam\ExamSession;
use App\Entity\Exam\ExamSuspension;

/**
 * An exam's supervision as read at one instant (ExamSupervision): the rows by name, the counts the
 * indicators show (connected, under way, finished, startable), the suspension holding the session, and
 * which of the head's gestures are offered.
 */
final readonly class ExamSupervisionView
{
    /**
     * @param list<ExamSupervisionRow>                                               $rows
     * @param array{connected: int, running: int, finished: int, startable: int} $counts
     */
    public function __construct(
        public ExamSession $session,
        public array $rows,
        public array $counts,
        public ?ExamSuspension $suspension,
        public bool $closable,
        public bool $suspendable,
    ) {
    }
}
