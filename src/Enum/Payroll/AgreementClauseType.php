<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * The closed catalogue of a collective agreement's clauses (conception § 16.1): each entry of a
 * convention's file (config/regulatory/conventions/idcc-<idcc>.yaml) is one of them, and the shape
 * of its value is checked by its type (`App\Service\Payroll\Agreement\AgreementClauseForms`).
 *
 * A type enters the code with the first convention that uses it (lot 9, « Où entre chaque type »):
 * these are the eleven of IDCC 3222.
 */
enum AgreementClauseType: string
{
    case MinimumWage = 'minimum_wage';
    case SeniorityBonus = 'seniority_bonus';
    case HolidayBonus = 'holiday_bonus';
    case OvertimeBands = 'overtime_bands';
    case PublicHolidays = 'public_holidays';
    case SickPay = 'sick_pay';
    case Provident = 'provident';
    case TrialPeriod = 'trial_period';
    case Notice = 'notice';
    case DismissalIndemnity = 'dismissal_indemnity';
    case RetirementIndemnity = 'retirement_indemnity';

    public function label(): string
    {
        return match ($this) {
            self::MinimumWage => 'Salaires minima conventionnels',
            self::SeniorityBonus => 'Prime d’ancienneté',
            self::HolidayBonus => 'Prime de vacances',
            self::OvertimeBands => 'Heures supplémentaires',
            self::PublicHolidays => 'Jours fériés',
            self::SickPay => 'Maintien de salaire en cas de maladie',
            self::Provident => 'Prévoyance et frais de santé',
            self::TrialPeriod => 'Période d’essai',
            self::Notice => 'Préavis',
            self::DismissalIndemnity => 'Indemnité de licenciement',
            self::RetirementIndemnity => 'Indemnité de départ ou de mise à la retraite',
        };
    }
}
