<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * What an arrest comes from, when the sick pay depends on it (step 9E.6): 2216 lifts its waiting period for a stay in
 * hospital or a work accident, whose seniority and duration are its own; the law lifts its own for a work accident alone
 * (D1226-3, a commuting accident left out).
 */
enum SickLeaveNature: string
{
    case Illness = 'illness';
    case Hospitalisation = 'hospitalisation';
    case WorkAccident = 'work_accident';

    public function label(): string
    {
        return match ($this) {
            self::Illness => 'Maladie, accident de trajet ou de la vie privée',
            self::Hospitalisation => 'Maladie avec hospitalisation',
            self::WorkAccident => 'Accident du travail ou maladie professionnelle',
        };
    }
}
