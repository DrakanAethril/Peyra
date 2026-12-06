<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Exam\ExamPresenceState;
use App\Service\Shared\FrenchFormat;

/** A candidate's presence at one instant (ExamPresence): its state, and since how many minutes when absent. */
final readonly class ExamPresenceReading
{
    public function __construct(public ExamPresenceState $state, public ?int $absentMinutes)
    {
    }

    /** « prêt », « connecté », « absent depuis 4 min », « absent depuis 1 h 05 », « jamais vu », « page fermée ». */
    public function text(): string
    {
        return ExamPresenceState::Absent === $this->state
            ? 'absent depuis '.FrenchFormat::duration((int) $this->absentMinutes)
            : mb_strtolower($this->state->label());
    }
}
