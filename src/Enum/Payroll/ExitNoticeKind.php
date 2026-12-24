<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/** How the notice of an end of contract was done and paid, as the DSN codes it (S21.G00.63.001; lot 13, § 5.1). */
enum ExitNoticeKind: string
{
    case Worked = '01';
    case Waived = '02';
    /** « Délai de prévenance » of a trial period, never a notice (63.001, CCH-11). */
    case TrialDelay = '60';
    /** No notice: a term, a misconduct, a conventional termination (CCH-12). */
    case None = '90';

    public function label(): string
    {
        return match ($this) {
            self::Worked => 'Préavis effectué et payé',
            self::Waived => 'Préavis non effectué et payé',
            self::TrialDelay => 'Délai de prévenance',
            self::None => 'Pas de préavis applicable',
        };
    }
}
