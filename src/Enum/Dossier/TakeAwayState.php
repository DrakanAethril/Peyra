<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where the last « Préparer l'archive » of a person stands (lot 6, step 6.4a). It says nothing of the archive
 * they already have, which stays downloadable until the new one replaces it.
 */
enum TakeAwayState: string implements HasBadge
{
    case Waiting = 'waiting';
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'En attente',
            self::Preparing => 'En préparation…',
            self::Ready => 'Prête',
            self::Failed => 'En échec',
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
}
