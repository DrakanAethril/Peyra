<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

/**
 * The six natures of a chunk of `peyra-dossier/1` (conception § 17.3.2), in the order a construction receives them:
 * `societe`, `ouverture`, `scenario`, then each month's `operations` and `paie`, then `missions`. The value is the
 * format's own word, the one a document writes in `"chunk"`.
 */
enum BuildChunkKind: string
{
    case Company = 'societe';
    case Opening = 'ouverture';
    case Scenario = 'scenario';
    case Operations = 'operations';
    case Payroll = 'paie';
    case Missions = 'missions';

    public function label(): string
    {
        return match ($this) {
            self::Company => 'Société',
            self::Opening => 'Ouverture',
            self::Scenario => 'Scénario',
            self::Operations => 'Opérations',
            self::Payroll => 'Paie',
            self::Missions => 'Missions',
        };
    }
}
