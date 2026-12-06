<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Dossier\Distribution\DistributionCopyFinished;
use App\Service\Exam\ExamSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A candidate's copy made or stopped goes to the exam's journal (lot 6, step 6.1a), through its door.
 */
#[AsEventListener]
final readonly class ExamCopyListener
{
    public function __construct(private ExamSessions $sessions)
    {
    }

    public function __invoke(DistributionCopyFinished $event): void
    {
        $this->sessions->recordCopy($event->copy, $event->at);
    }
}
