<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * What qualifies an exit beyond its reason (step 4.8a): a dismissal for a serious or a gross misconduct
 * (« faute grave », « faute lourde » : neither notice nor legal indemnity, L1234-1 and L1234-9; the
 * compensatory paid leave stays due, L3141-28), and the early termination of a fixed-term contract by the
 * employer outside the cases the law allows (L1243-4: damages and the end-of-contract indemnity), or for a
 * serious misconduct (neither). Null: the reason alone says it.
 */
enum ExitGround: string
{
    case SeriousMisconduct = 'serious_misconduct';
    case GrossMisconduct = 'gross_misconduct';
    case EmployerInitiative = 'employer_initiative';

    public function label(): string
    {
        return match ($this) {
            self::SeriousMisconduct => 'Faute grave',
            self::GrossMisconduct => 'Faute lourde',
            self::EmployerInitiative => 'À l’initiative de l’employeur, hors faute grave, force majeure ou inaptitude',
        };
    }

    /** The reasons this ground qualifies. */
    public function allows(ExitReason $reason): bool
    {
        return match ($this) {
            self::SeriousMisconduct => ExitReason::PersonalDismissal === $reason || ExitReason::EarlyTermination === $reason,
            self::GrossMisconduct => ExitReason::PersonalDismissal === $reason,
            self::EmployerInitiative => ExitReason::EarlyTermination === $reason,
        };
    }

    public function isMisconduct(): bool
    {
        return self::EmployerInitiative !== $this;
    }
}
