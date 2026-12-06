<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/** Where a period of the e-reporting stands at the dossier's date (lot 6, step 6.3h; EReportingPeriods::state()). */
enum EReportingPeriodState: string implements HasBadge
{
    /** The period is not over: nothing is transmitted before its end. */
    case Upcoming = 'upcoming';
    /** Over, operations to transmit, the deadline not passed. */
    case ToFile = 'to_file';
    /** The deadline passed and nothing was transmitted. */
    case Late = 'late';
    /** Transmitted and accepted (300 Déposée). */
    case Filed = 'filed';
    /** Over, and no operation to transmit. */
    case Empty = 'empty';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'En cours',
            self::ToFile => 'À préparer',
            self::Late => 'En retard',
            self::Filed => 'Déposée',
            self::Empty => 'Rien à transmettre',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Upcoming, self::Empty => BadgeTone::Neutral,
            self::ToFile => BadgeTone::Info,
            self::Late => BadgeTone::Danger,
            self::Filed => BadgeTone::Success,
        };
    }
}
