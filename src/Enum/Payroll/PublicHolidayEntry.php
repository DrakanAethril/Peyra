<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * What an employee did on a public holiday, under an agreement that guarantees some (1979, step 9D.4), chosen on the payslip: off
 * with pay, at rest, at work, and - when a compensation is due - whether it is a day paid or a day of rest given. Which of them a day
 * allows is PublicHolidayRights'.
 */
enum PublicHolidayEntry: string
{
    case DayOff = 'off';
    case Rest = 'rest';
    case Worked = 'worked';
    case WorkedPaid = 'worked_paid';
    case WorkedRest = 'worked_rest';
    case RestPaid = 'rest_paid';
    case RestRest = 'rest_rest';

    public function label(): string
    {
        return match ($this) {
            self::DayOff => 'Chômé et payé',
            self::Rest => 'Jour de repos du salarié',
            self::Worked => 'Travaillé, sans compensation due',
            self::WorkedPaid => 'Travaillé, une journée payée en plus',
            self::WorkedRest => 'Travaillé, compensé par un repos',
            self::RestPaid => 'Jour de repos, une journée payée en plus',
            self::RestRest => 'Jour de repos, compensé par un repos',
        };
    }

    public function isWorked(): bool
    {
        return \in_array($this, [self::Worked, self::WorkedPaid, self::WorkedRest], true);
    }

    /** One more day of pay on the payslip. */
    public function paysDay(): bool
    {
        return \in_array($this, [self::WorkedPaid, self::RestPaid], true);
    }

    /** One more day of rest, which no line of the payslip shows. */
    public function givesRest(): bool
    {
        return \in_array($this, [self::WorkedRest, self::RestRest], true);
    }
}
