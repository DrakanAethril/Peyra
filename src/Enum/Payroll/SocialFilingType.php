<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/** Whether a filing on the simulated social portal is a first one, or takes whole the place of one already accepted (lot 13, § 2.1). */
enum SocialFilingType: string
{
    case Normal = 'normal';
    case Replace = 'replace';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normale',
            self::Replace => 'Annule et remplace',
        };
    }
}
