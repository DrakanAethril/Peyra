<?php

declare(strict_types=1);

namespace App\Enum\Tax;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/** Where a VAT return stands (design-ux.md § 3.2 « Déclarations de TVA »); filing and liquidation come with steps 3.1b and 3.2. */
enum VatReturnState: string implements HasBadge
{
    case ToPrepare = 'to_prepare';
    case Prepared = 'prepared';

    public function label(): string
    {
        return match ($this) {
            self::ToPrepare => 'À préparer',
            self::Prepared => 'Préparée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::ToPrepare => BadgeTone::Warning,
            self::Prepared => BadgeTone::Info,
        };
    }
}
