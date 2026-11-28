<?php

declare(strict_types=1);

namespace App\Enum\Analytics;

/** The analytic operations that exist in the analytic accounting only (AnalyticMovement). */
enum AnalyticMovementKind: string
{
    /** Charges of an account moved from a section to others: the lines sum to zero. */
    case Reallocation = 'reallocation';
    /** A charge the general accounting does not carry (the owner's work, the equity's remuneration). */
    case Supplementary = 'supplementary';
    /** A charge counted differently in the costs (a use depreciation instead of the book one): + or −. */
    case IncorporationDifference = 'incorporation_difference';

    public function label(): string
    {
        return match ($this) {
            self::Reallocation => 'Reventilation',
            self::Supplementary => 'Charge supplétive',
            self::IncorporationDifference => 'Différence d’incorporation',
        };
    }

    public function needsAccount(): bool
    {
        return self::Reallocation === $this;
    }
}
