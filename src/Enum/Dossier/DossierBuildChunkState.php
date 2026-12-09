<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where a chunk of a construction stands (conception § 17.5.1): being installed (passes run until it is), installed,
 * failed - the template went back to the chunk's step point, the error said -, or rewound (a return before it, step
 * 10.10: its document stays in the construction's history).
 */
enum DossierBuildChunkState: string implements HasBadge
{
    case Installing = 'installing';
    case Installed = 'installed';
    case Failed = 'failed';
    case Rewound = 'rewound';

    public function label(): string
    {
        return match ($this) {
            self::Installing => 'En cours d’installation',
            self::Installed => 'Installé',
            self::Failed => 'En échec',
            self::Rewound => 'Revenu',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Installing => BadgeTone::Info,
            self::Installed => BadgeTone::Success,
            self::Failed => BadgeTone::Danger,
            self::Rewound => BadgeTone::Neutral,
        };
    }
}
