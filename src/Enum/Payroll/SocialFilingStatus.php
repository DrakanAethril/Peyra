<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/** The simulated social portal's answer to a filing (lot 13, § 5.1): a rejected one counts for nothing, the next is still a first one. */
enum SocialFilingStatus: string implements HasBadge
{
    case Accepted = 'accepted';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Accepted => 'Acceptée',
            self::Rejected => 'Rejetée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Accepted => BadgeTone::Success,
            self::Rejected => BadgeTone::Danger,
        };
    }
}
