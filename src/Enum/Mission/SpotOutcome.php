<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * What the student did with an error to find on a pièce (design-ux.md § 3.5, « Erreurs repérées »):
 * corrected (the wrong value is gone), reported (an anomaly on the pièce), or missed (the wrong
 * value stayed).
 */
enum SpotOutcome: string
{
    case Corrected = 'corrected';
    case Reported = 'reported';
    case Missed = 'missed';

    public function label(): string
    {
        return match ($this) {
            self::Corrected => 'Repérée (corrigée)',
            self::Reported => 'Repérée (signalée)',
            self::Missed => 'Non repérée',
        };
    }

    public function isSpotted(): bool
    {
        return self::Missed !== $this;
    }
}
