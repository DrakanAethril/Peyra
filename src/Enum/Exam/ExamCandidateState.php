<?php

declare(strict_types=1);

namespace App\Enum\Exam;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where a candidate's time stands, read from their facts at each request by ExamClock (lot 6, step
 * 6.1b), never stored: waiting for their start, under way, held by a suspension of the session,
 * finished - handed in, or their deadline passed.
 */
enum ExamCandidateState: string implements HasBadge
{
    case Waiting = 'waiting';
    case Running = 'running';
    case Suspended = 'suspended';
    case Finished = 'finished';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'En attente',
            self::Running => 'En cours',
            self::Suspended => 'Suspendu',
            self::Finished => 'Terminé',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Waiting => BadgeTone::Neutral,
            self::Running => BadgeTone::Info,
            self::Suspended => BadgeTone::Warning,
            self::Finished => BadgeTone::Success,
        };
    }
}
