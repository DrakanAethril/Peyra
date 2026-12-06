<?php

declare(strict_types=1);

namespace App\Enum\Exam;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where an exam session stands, read from its facts at each display (ExamSessionStatus), never stored:
 * its copies being made, ready to start, under way, suspended, every candidate's end written, closed.
 */
enum ExamSessionState: string implements HasBadge
{
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Running = 'running';
    case Suspended = 'suspended';
    case Finished = 'finished';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Preparing => 'En préparation',
            self::Ready => 'Prête',
            self::Running => 'En cours',
            self::Suspended => 'Suspendue',
            self::Finished => 'Terminée',
            self::Closed => 'Close',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Preparing => BadgeTone::Neutral,
            self::Ready => BadgeTone::Info,
            self::Running => BadgeTone::Info,
            self::Suspended => BadgeTone::Warning,
            self::Finished => BadgeTone::Success,
            self::Closed => BadgeTone::Neutral,
        };
    }
}
