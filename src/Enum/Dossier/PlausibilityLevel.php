<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

/** How much a plausibility signal asks of the teacher (conception § 17.4.4): « à regarder », or a plain information. */
enum PlausibilityLevel: string
{
    case Look = 'look';
    case Info = 'info';

    public function label(): string
    {
        return match ($this) {
            self::Look => 'À regarder',
            self::Info => 'Information',
        };
    }
}
