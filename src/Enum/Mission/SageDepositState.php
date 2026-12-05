<?php

declare(strict_types=1);

namespace App\Enum\Mission;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where a Sage deposit stands (lot 8, step 8.3): read and waiting for the background, being made
 * (its dossier copied and written), ready to read, failed - said on its line, « Relancer » - or
 * replaced by a later deposit of the same copy (a line of history, without a dossier).
 */
enum SageDepositState: string implements HasBadge
{
    case Pending = 'pending';
    case Making = 'making';
    case Ready = 'ready';
    case Failed = 'failed';
    case Replaced = 'replaced';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente',
            self::Making => 'En fabrication',
            self::Ready => 'Prêt',
            self::Failed => 'Échoué',
            self::Replaced => 'Remplacé',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Pending, self::Making => BadgeTone::Info,
            self::Ready => BadgeTone::Success,
            self::Failed => BadgeTone::Danger,
            self::Replaced => BadgeTone::Neutral,
        };
    }
}
