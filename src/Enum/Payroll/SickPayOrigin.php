<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/** Which regime pays a day of sick leave (conception § 16.3): the law's (D1226-1) or the collective agreement's. */
enum SickPayOrigin: string
{
    case Legal = 'legal';
    case Agreement = 'agreement';

    public function label(): string
    {
        return match ($this) {
            self::Legal => 'Légal',
            self::Agreement => 'Conventionnel',
        };
    }
}
