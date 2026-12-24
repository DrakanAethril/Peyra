<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where the DSN of a month stands, read from its filings (lot 13, § 6.1), never stored. Nothing filed says so and no
 * more, whatever the day: only a filing is late, so that a dossier older than the portal shows no fault.
 */
enum MonthlyFilingState: string implements HasBadge
{
    case NotFiled = 'not_filed';
    case Filed = 'filed';
    case FiledLate = 'filed_late';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::NotFiled => 'Non déposée',
            self::Filed => 'Déposée',
            self::FiledLate => 'Déposée en retard',
            self::Rejected => 'Rejetée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::NotFiled => BadgeTone::Neutral,
            self::Filed => BadgeTone::Success,
            self::FiledLate => BadgeTone::Warning,
            self::Rejected => BadgeTone::Danger,
        };
    }
}
