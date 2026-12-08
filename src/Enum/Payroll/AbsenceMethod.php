<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * How a payslip values an hour of absence (the user's decision of 2026-12-08): the hourly rate the absences
 * entered in hours come off at - an absence, the paid leave taken, the sick leave - and that the salary kept
 * for them is paid at, so that a leave paid in full gives back exactly what it took.
 *
 * - **Horaire réel du mois** (RealHours, the default of a new payslip): the salary over the hours the
 *   employee would have worked in the payslip's month - its working days, Monday to Friday less the public
 *   holidays, all taken as days off, times a day's hours (PayslipMonth::realHours()). The retenue is strictly proportional to the
 *   absence, whatever the month.
 * - **Horaire mensuel moyen** (AverageHours): the salary over the contract's monthly hours (151,67 h for 35 h
 *   a week), the same rate every month. Every payslip made before the choice existed was calculated so, and is
 *   read so: its elements name no method.
 *
 * Each payslip keeps its own (PayslipElements): changing the default never calculates an earlier payslip again.
 */
enum AbsenceMethod: string
{
    case RealHours = 'real_hours';
    case AverageHours = 'average_hours';

    /** What the « Éléments du mois » card selects for a payslip not yet calculated. */
    public const self DEFAULT = self::RealHours;

    /** What a payslip whose elements name no method was calculated with: every one made before 2026-12-08. */
    public const self BEFORE_THE_CHOICE = self::AverageHours;

    public function label(): string
    {
        return match ($this) {
            self::RealHours => 'Horaire réel du mois',
            self::AverageHours => 'Horaire mensuel moyen',
        };
    }

    /** The line printed faintly at the foot of a payslip, on screen and on paper. */
    public function watermark(): string
    {
        return 'Retenue pour absence calculée sur l’'.lcfirst($this->label());
    }

    /** @return list<array{value: string, label: string}> the options of the card's list, the default first */
    public static function options(): array
    {
        return array_map(static fn (self $method): array => ['value' => $method->value, 'label' => $method->label()], self::cases());
    }
}
