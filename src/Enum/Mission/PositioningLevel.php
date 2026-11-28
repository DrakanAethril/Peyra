<?php

declare(strict_types=1);

namespace App\Enum\Mission;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * A student's positioning on an activity of the référentiel (conception § 6; design-ui.md § 4.9),
 * keyed `1` to `4` on the correction screen.
 */
enum PositioningLevel: int implements HasBadge
{
    case NotAcquired = 1;
    case Acquiring = 2;
    case Acquired = 3;
    case Mastered = 4;

    public function label(): string
    {
        return match ($this) {
            self::NotAcquired => 'Non acquis',
            self::Acquiring => 'En cours d’acquisition',
            self::Acquired => 'Acquis',
            self::Mastered => 'Maîtrisé',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::NotAcquired => BadgeTone::Neutral,
            self::Acquiring => BadgeTone::Warning,
            self::Acquired => BadgeTone::Info,
            self::Mastered => BadgeTone::Success,
        };
    }
}
