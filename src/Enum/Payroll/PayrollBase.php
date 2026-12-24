<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * The « assiette » of an item of the plan de paie: the quantity its rate multiplies. The payslip
 * engine (step 4.3) reads each one; the plan only names it. A flat item (« forfait », the health
 * insurance of a company contract) has no base: its rate is an amount. The paid leave of the month
 * stands on two: its hours, taken off the salary, and its pay - the better of the salary kept
 * (« maintien ») and the tenth of the reference period's gross pay, the item's rate being the tenth.
 * The forfait social on the provident schemes stands on the employer's share of the contributions of
 * the payslip's « complémentaire santé » and « prévoyance » lines. Step 4.3d adds the days of the
 * month outside the contract (an employee hired or leaving during the month), their rate the salary
 * over the days of the month, and the sick pay: the hours whose salary is kept, at the hourly rate
 * times the item's rate, less the daily allowances of the social security entered beside them.
 * Step 4.3e adds the end of a contract: the end-of-contract indemnity of a fixed-term contract (the
 * contract's gross pay times the item's rate), the compensatory paid leave indemnity (the days left, as
 * the paid leave), the legal dismissal indemnity and the conventional termination indemnity (items not
 * subject, their exempt regime read by PayslipSeverance), the part of either subject to the CSG and the
 * CRDS, and the part of a conventional termination's exempt from contributions, which the employer's
 * specific contribution stands on.
 * Step 4.8a adds the notice the employer waived and pays (« préavis non effectué payé »: its calendar days in
 * the month, taken off and paid back as the compensatory indemnity), the mise à la retraite indemnity (not
 * subject, for its exempt part), and three items of gross pay: the part of an indemnity of rupture subject to
 * contributions, the voluntary retirement indemnity and the damages of a fixed-term contract broken early by
 * the employer (wholly subject) - PayslipSeverance reads all of them.
 * Step 9A.6 adds the conventional seniority bonus (rubrique 1015): the amount the collective agreement gives the
 * employee's level and seniority, or its complement over the company's own bonus (1010) - AgreementSeniority.
 * Step 9A.7 adds the holiday bonus (rubrique 1350): the paid leave pay of the payslip times the clause's rate, kept
 * out of the tenth of the paid leave. A public holiday worked (rubrique 1150) stands on the hours entered, its rate
 * the contract's hourly rate times the clause's premium.
 * Step 9D.2 adds the structural hours of a contract under a collective time above the legal one (1979: 17.33 of 169 a month),
 * overtime every month, at the hourly rate raised by the clause's premium.
 * Step 9D.4 adds the public holidays paid once more (rubrique 1155): the days chosen on the payslip, in hours of the contract's day,
 * at its average hourly rate.
 * Step 9E.1 adds the paid break of an agreement (2216: 5 % of the hours, at the base rate, not work): the contract's, part of the salary
 * of the month like the hours it goes with, and that of the overtime or complementary hours of the payslip, without their premium.
 * Step 9B.10b adds the gross pay of a fixed-term contract, nil under any other: the employer's 1 % for the training
 * account of the holders of such contracts (CPF-CDD, L6331-6 of the code du travail) - an apprentice's contract is not one.
 */
enum PayrollBase: string
{
    case ContractHours = 'contract_hours';
    case EnteredHours = 'entered_hours';
    case EnteredCount = 'entered_count';
    case EnteredAmount = 'entered_amount';
    case PaidLeaveHours = 'paid_leave_hours';
    case PaidLeavePay = 'paid_leave_pay';
    case BaseSalary = 'base_salary';
    case Gross = 'gross';
    case CsgBase = 'csg_base';
    case MonthlyCeiling = 'monthly_ceiling';
    case Flat = 'flat';
    case OvertimePay = 'overtime_pay';
    case OvertimeHours = 'overtime_hours';
    case ProvidentEmployer = 'provident_employer';
    case BenefitsInKind = 'benefits_in_kind';
    case NetTaxable = 'net_taxable';
    case EntryExitDays = 'entry_exit_days';
    case SickPay = 'sick_pay';
    case FixedTermEnd = 'fixed_term_end';
    case LeaveCompensation = 'leave_compensation';
    case Dismissal = 'dismissal';
    case ConventionalBreak = 'conventional_break';
    case SeveranceCsg = 'severance_csg';
    case ConventionalExempt = 'conventional_exempt';
    case NoticePay = 'notice_pay';
    case MandatoryRetirement = 'mandatory_retirement';
    case SeveranceSubject = 'severance_subject';
    case RetirementDeparture = 'retirement_departure';
    case EarlyTerminationDamages = 'fixed_term_damages';
    case AgreementSeniority = 'agreement_seniority';
    case HolidayBonus = 'holiday_bonus';
    case FixedTermGross = 'fixed_term_gross';
    case StructuralHours = 'structural_hours';
    case PublicHolidayDays = 'public_holiday_days';
    case PaidBreak = 'paid_break';
    case ExtraHoursBreak = 'extra_hours_break';
    case AnnualBonus = 'annual_bonus';

    public function label(): string
    {
        return match ($this) {
            self::ContractHours => 'Horaire du contrat',
            self::EnteredHours => 'Heures du mois',
            self::EnteredCount => 'Nombre du mois',
            self::EnteredAmount => 'Montant du mois',
            self::PaidLeaveHours => 'Heures de congés payés',
            self::PaidLeavePay => 'Congés payés : maintien ou dixième',
            self::BaseSalary => 'Salaire de base',
            self::Gross => 'Salaire brut',
            self::CsgBase => 'Assiette CSG et CRDS',
            self::MonthlyCeiling => 'Plafond mensuel',
            self::Flat => 'Forfait (sans base)',
            self::OvertimePay => 'Rémunération des heures sup.',
            self::OvertimeHours => 'Heures supplémentaires',
            self::ProvidentEmployer => 'Part patronale prévoyance et santé',
            self::BenefitsInKind => 'Avantages en nature',
            self::NetTaxable => 'Net imposable',
            self::EntryExitDays => 'Jours hors contrat du mois',
            self::SickPay => 'Maintien maladie : heures, IJSS déduites',
            self::FixedTermEnd => 'Brut du CDD (fin de contrat)',
            self::LeaveCompensation => 'Congés payés non pris : maintien ou dixième',
            self::Dismissal => 'Indemnité légale de licenciement',
            self::ConventionalBreak => 'Indemnité de rupture conventionnelle',
            self::SeveranceCsg => 'Indemnité de rupture soumise à CSG',
            self::ConventionalExempt => 'Rupture conventionnelle ou mise à la retraite exonérée',
            self::NoticePay => 'Préavis non effectué payé',
            self::MandatoryRetirement => 'Indemnité de mise à la retraite',
            self::SeveranceSubject => 'Indemnité de rupture soumise à cotisations',
            self::RetirementDeparture => 'Indemnité de départ à la retraite',
            self::EarlyTerminationDamages => 'Dommages-intérêts du CDD rompu',
            self::AgreementSeniority => 'Prime d’ancienneté conventionnelle',
            self::HolidayBonus => 'Indemnité de congés payés du bulletin (prime de vacances)',
            self::FixedTermGross => 'Salaire brut d’un CDD',
            self::StructuralHours => 'Heures structurelles du contrat',
            self::PublicHolidayDays => 'Jours fériés payés en plus',
            self::PaidBreak => 'Temps de pause des heures du contrat',
            self::ExtraHoursBreak => 'Temps de pause des heures en plus',
            self::AnnualBonus => 'Mois de base de la prime annuelle',
        };
    }

    /**
     * The items of gross pay an indemnity of rupture pays (step 4.8a): read after the compensatory paid leave,
     * which they do not enter, and subject to the CSG without abatement.
     */
    public function isSeveranceGross(): bool
    {
        return \in_array($this, [self::SeveranceSubject, self::RetirementDeparture, self::EarlyTerminationDamages], true);
    }

    /** The items not subject an indemnity of rupture pays, for its part exempt from contributions. */
    public function isSeveranceExempt(): bool
    {
        return \in_array($this, [self::Dismissal, self::ConventionalBreak, self::MandatoryRetirement], true);
    }

    /**
     * The clauses of the collective agreement a conventional base may read (its rate's key), none for any other base. Hours
     * entered read, when their rate is a clause's, the premium of a public holiday worked (step 9A.7) or of a band of
     * overtime (step 9B.5b); a number entered, the value of a meal (step 9D.3); sick pay, the rate of a period of the conventional maintenance (step 9A.9a); the gross pay, a
     * contribution of the branch's provident scheme (step 9C.3).
     *
     * @return list<AgreementClauseType>
     */
    public function agreementClauses(): array
    {
        return match ($this) {
            self::AgreementSeniority => [AgreementClauseType::SeniorityBonus],
            self::HolidayBonus => [AgreementClauseType::HolidayBonus],
            self::EnteredHours => [AgreementClauseType::PublicHolidays, AgreementClauseType::OvertimeBands],
            self::EnteredCount => [AgreementClauseType::MealBenefit],
            self::StructuralHours => [AgreementClauseType::OvertimeBands],
            self::PublicHolidayDays => [AgreementClauseType::PublicHolidays],
            self::PaidBreak, self::ExtraHoursBreak => [AgreementClauseType::PaidBreak],
            self::AnnualBonus => [AgreementClauseType::AnnualBonus],
            self::SickPay => [AgreementClauseType::SickPay],
            self::Gross => [AgreementClauseType::Provident],
            default => [],
        };
    }

    /**
     * Gross pay the tenth of the paid leave does not count (step 9A.7): the holiday bonus, paid on the leave pay itself, and the annual
     * bonus, which its text leaves out (2216, art. 3.6, step 9E.3).
     * The compensatory leave of the last month and the provision for paid leave leave it out of their reference.
     */
    public function isOutsideLeaveTenth(): bool
    {
        return \in_array($this, [self::HolidayBonus, self::AnnualBonus], true);
    }

    /** Only the gross salary is cut into brackets of the ceiling (tranche 1, tranche 2…). */
    public function takesCeiling(): bool
    {
        return self::Gross === $this;
    }
}
