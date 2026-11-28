<?php

declare(strict_types=1);

namespace App\Enum\Tax;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/** Where a VAT return stands (design-ux.md § 3.2 « Déclarations de TVA »): prepared, then filed on the simulated tax portal (step 3.2), after which it no longer changes. */
enum VatReturnState: string implements HasBadge
{
    case ToPrepare = 'to_prepare';
    case Prepared = 'prepared';
    case Filed = 'filed';

    public function label(): string
    {
        return match ($this) {
            self::ToPrepare => 'À préparer',
            self::Prepared => 'Préparée',
            self::Filed => 'Déposée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::ToPrepare => BadgeTone::Warning,
            self::Prepared => BadgeTone::Info,
            self::Filed => BadgeTone::Success,
        };
    }

    /** Prepared, or filed since: what the liquidation, the next return's carried credit and the portal read. */
    public function isPrepared(): bool
    {
        return self::ToPrepare !== $this;
    }
}
