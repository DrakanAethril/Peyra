<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Exam\ExamPresenceState;

/** A candidate's presence at one instant (ExamPresence): its state, and since how many minutes when absent. */
final readonly class ExamPresenceReading
{
    public function __construct(public ExamPresenceState $state, public ?int $absentMinutes)
    {
    }

    /** « prêt », « connecté », « absent depuis 4 min », « jamais vu ». */
    public function text(): string
    {
        return ExamPresenceState::Absent === $this->state
            ? 'absent depuis '.$this->absentMinutes."\u{00A0}min"
            : mb_strtolower($this->state->label());
    }
}
