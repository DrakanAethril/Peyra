<?php

declare(strict_types=1);

namespace App\Enum\Mission;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where one dossier stands between the gift of a mission that begins with the months before it and the moment its
 * student may open it (step 12.4, MissionPrelude): waiting for its turn, being prepared, ready, or failed - « Relancer »
 * puts a failed one back in the queue.
 */
enum MissionPreparationState: string implements HasBadge
{
    case Waiting = 'waiting';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'En attente de préparation',
            self::Preparing => 'En préparation',
            self::Ready => 'Prêt',
            self::Failed => 'Préparation en échec',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Waiting => BadgeTone::Neutral,
            self::Preparing => BadgeTone::Info,
            self::Ready => BadgeTone::Success,
            self::Failed => BadgeTone::Danger,
        };
    }

    /** Still to be prepared: waiting, or left half way by a process that stopped. */
    public function isPending(): bool
    {
        return self::Waiting === $this || self::Preparing === $this;
    }
}
