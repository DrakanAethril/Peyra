<?php

declare(strict_types=1);

namespace App\Enum\Exam;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Whether a candidate's page is open, read from when it last asked for its state (lot 6, step 6.1d;
 * ExamPresence), never stored: ready on the waiting page, connected, absent, never seen - and, once the
 * candidate's time is over, their page closed (not an absence).
 */
enum ExamPresenceState: string implements HasBadge
{
    case Ready = 'ready';
    case Connected = 'connected';
    case Absent = 'absent';
    case NeverSeen = 'never_seen';
    case Left = 'left';

    public function label(): string
    {
        return match ($this) {
            self::Ready => 'Prêt',
            self::Connected => 'Connecté',
            self::Absent => 'Absent',
            self::NeverSeen => 'Jamais vu',
            self::Left => 'Page fermée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Ready, self::Connected => BadgeTone::Success,
            self::Absent => BadgeTone::Warning,
            self::NeverSeen, self::Left => BadgeTone::Neutral,
        };
    }
}
