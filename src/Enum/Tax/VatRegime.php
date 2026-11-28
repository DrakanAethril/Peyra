<?php

declare(strict_types=1);

namespace App\Enum\Tax;

/**
 * The VAT regime of a dossier (step 3.1a): the réel normal, monthly or quarterly, or the franchise en
 * base. The réel simplifié (CA12) is not built (plan README § 9 bis): it ends on 1 January 2027.
 */
enum VatRegime: string
{
    case NormalMonthly = 'normal_monthly';
    case NormalQuarterly = 'normal_quarterly';
    case Franchise = 'franchise';

    public function label(): string
    {
        return match ($this) {
            self::NormalMonthly => 'Réel normal · mensuel',
            self::NormalQuarterly => 'Réel normal · trimestriel',
            self::Franchise => 'Franchise en base',
        };
    }

    /** Months a return covers; null when the dossier files none. */
    public function months(): ?int
    {
        return match ($this) {
            self::NormalMonthly => 1,
            self::NormalQuarterly => 3,
            self::Franchise => null,
        };
    }
}
