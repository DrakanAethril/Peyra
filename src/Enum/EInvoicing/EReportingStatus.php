<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * The status of a transmission of the e-reporting (lot 6, step 6.3h; specifications externes v3.2, § 3.7.10):
 * 300 Déposée, transmitted to the administration, or 301 Rejetée, not transmitted. Their definitions are data,
 * `config/einvoicing/ereporting.yaml` (EReportingCodes), which EReportingCodesTest holds equal to this enum.
 */
enum EReportingStatus: int implements HasBadge
{
    case Deposited = 300;
    case Rejected = 301;

    public function label(): string
    {
        return match ($this) {
            self::Deposited => 'Déposée',
            self::Rejected => 'Rejetée',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Deposited => BadgeTone::Success,
            self::Rejected => BadgeTone::Danger,
        };
    }
}
