<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * The closed catalogue of a collective agreement's clauses (conception § 16.1): each entry of a
 * convention's file (config/regulatory/conventions/idcc-<idcc>.yaml) is one of them, and the shape
 * of its value is checked by its type (`App\Service\Payroll\Agreement\AgreementClauseForms`).
 *
 * A type enters the code with the first convention that uses it (lot 9, « Où entre chaque type »):
 * the eleven of IDCC 3222, then the working time of 1486 (`working_time_forfaits`) and its health scheme
 * (`health`, beside `provident`: one clause of each type a day), step 9C.1, and its apprentices' pay
 * (`apprentice_pay`), step 9C.5, and the meals of 1979's staff (`meal_benefit`), step 9D.1; the paid break (`paid_break`) and the
 * annual bonus (`annual_bonus`) of 2216, step 9E.1.
 */
enum AgreementClauseType: string
{
    case MinimumWage = 'minimum_wage';
    case ApprenticePay = 'apprentice_pay';
    case SeniorityBonus = 'seniority_bonus';
    case WorkingTimeForfaits = 'working_time_forfaits';
    case HolidayBonus = 'holiday_bonus';
    case OvertimeBands = 'overtime_bands';
    case PublicHolidays = 'public_holidays';
    case MealBenefit = 'meal_benefit';
    case PaidBreak = 'paid_break';
    case AnnualBonus = 'annual_bonus';
    case SickPay = 'sick_pay';
    case Provident = 'provident';
    case Health = 'health';
    case TrialPeriod = 'trial_period';
    case Notice = 'notice';
    case DismissalIndemnity = 'dismissal_indemnity';
    case RetirementIndemnity = 'retirement_indemnity';

    /**
     * A rate read in this clause is a contribution shared between the employee and the employer (step 9C.3): each side
     * carries its share, in percent, which the branch leaves to the company.
     */
    public function isShared(): bool
    {
        return self::Provident === $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::MinimumWage => 'Salaires minima conventionnels',
            self::ApprenticePay => 'Rémunération des apprentis',
            self::SeniorityBonus => 'Prime d’ancienneté',
            self::WorkingTimeForfaits => 'Modalités de durée du travail',
            self::HolidayBonus => 'Prime de vacances',
            self::OvertimeBands => 'Heures supplémentaires',
            self::PublicHolidays => 'Jours fériés',
            self::MealBenefit => 'Nourriture du personnel',
            self::PaidBreak => 'Temps de pause rémunéré',
            self::AnnualBonus => 'Prime annuelle',
            self::SickPay => 'Maintien de salaire en cas de maladie',
            self::Provident => 'Prévoyance et frais de santé',
            self::Health => 'Complémentaire santé',
            self::TrialPeriod => 'Période d’essai',
            self::Notice => 'Préavis',
            self::DismissalIndemnity => 'Indemnité de licenciement',
            self::RetirementIndemnity => 'Indemnité de départ ou de mise à la retraite',
        };
    }
}
