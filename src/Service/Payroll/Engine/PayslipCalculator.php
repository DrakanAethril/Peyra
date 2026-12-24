<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\FiledHours;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Enum\Payroll\PayslipUnit;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\AgreementSeniority;
use App\Service\Payroll\Agreement\AgreementSickPay;
use App\Service\Payroll\Agreement\Clause\HolidayBonusClause;
use App\Service\Payroll\Agreement\Clause\MealBenefitClause;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\PublicHolidayRights;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The payslip engine (lot 4, step 4.3): a pure function from a PayslipInput to a Payslip - no
 * database, no clock, no rate written here. Each rubrique of the plan de paie is read for what it
 * says (its base, the source of its rate, its conditions) and becomes a line that explains itself.
 *
 * Step 4.3a calculates the gross pay, step 4.3b the contributions (PayslipContributions), step 4.3c
 * the items not subject (read as an element of gross pay is), then the deductions, the net figures and
 * the year to date (PayslipNet). The gross pay:
 * - the salary of the contract, mensualised: its monthly hours at the hourly rate, the amount being
 *   the salary itself (an hourly rate rounded to four decimals would miss it by a few cents);
 * - hours entered (overtime, complementary hours, an absence) at the hourly rate, raised by the
 *   premium the rubrique names; an absence is taken off at the rate of the method the payslip names
 *   (AbsenceMethod, 2026-12-08: the month's real hourly rate, or the contract's, DECISIONS 4.3a, which every
 *   payslip made before used), and so are the paid leave taken and the sick leave. The hourly rate of overtime and complementary hours counts the
 *   month's benefits in kind (the rubriques marked so): (salary + benefits) ÷ monthly hours, then
 *   the premium - the base of the premium includes them (Code du travail L3121-36, circulaire DRT
 *   94-4 du 21 avril 1994);
 * - a percent of the base salary (the seniority bonus, its rate entered in the month);
 * - a number at a price (meals provided, valued at the regulatory amount);
 * - an amount entered (a bonus, a company car);
 * - the paid leave: its hours off the salary, and its pay, the better of the salary kept and the
 *   tenth of the reference period's gross pay for the days taken (L3141-24);
 * - step 4.3d: the days of the month outside the contract (hired or leaving during the month), the
 *   sick pay (the salary kept less the daily allowances), and the absences cut so that they never take
 *   more than the salary (PayslipPresence). The month's ceiling and SMIC of reference follow
 *   (PayslipMonth, PayslipPresence::ratio()).
 * - step 4.3e: the end of a contract, once the month's gross pay is known - the end-of-contract indemnity
 *   of a fixed-term contract reaching its term (the contract's gross pay times its rate), then the
 *   compensatory paid leave indemnity (the paid leave's rule on the days left, its tenth on a reference
 *   that includes the month and that indemnity); among the items not subject, the dismissal or conventional
 *   termination indemnity (PayslipSeverance).
 * - step 4.8a: the notice the employer waived and pays - its calendar days in the month taken off the salary
 *   and paid back as the compensatory indemnity, so that it is gross pay like the salary it replaces (L1234-5)
 *   and enters the tenth of the paid leave; the end-of-contract indemnity also due to a fixed-term contract the
 *   employer broke early (L1243-4); after the compensatory paid leave, which they do not enter, the items of
 *   gross pay an indemnity of rupture pays (its part subject to contributions, a voluntary retirement's, the
 *   damages of a fixed-term contract) - the part exempt from contributions stays among the items not subject.
 * - step 4.4b: what was changed by hand (PayslipAdjustments) - a rubrique removed is not read, one
 *   added is read whatever its condition of status, a value forced replaces the calculated one and what
 *   follows it is calculated from it.
 * - step 9A.6: the conventional seniority bonus, once the other gross rows are made and adjusted - in mode
 *   `minimum` it completes the company's own bonus as the payslip pays it.
 * - step 9A.7: the holiday bonus, the clause's rate of the paid leave pay as the payslip pays it, kept out of the
 *   tenth of the compensatory leave; the premium of the hours worked on a public holiday, at the contract's hourly
 *   rate times the clause's premium.
 * - step 9A.9b: the conventional sick pay capped at the net the employee would have received (PayslipSickPayCap), the
 *   engine run again without the arrest, then with what the cap takes off.
 * - step 9C.1: under a forfait counted in days, overtime is refused; the holiday bonus paid on all leave pay (1486)
 *   counts the compensatory indemnity too.
 * - step 9D.2: under a collective time above the legal one (1979, 39 hours a week), the contract's structural overtime is a
 *   line of its own, paid every month at the hourly rate raised by the clause's premium; the base salary pays the other hours. An hour
 *   or a day of absence, the salary kept on leave or sickness and the notice are then worth their share of the two together
 *   (L3121-31, L3141-24 II), PayslipEmployee::averageRate().
 * - step 9D.3: the meals an agreement owes (1979): a number at the value its clause gives a meal on the payslip's day, a benefit in kind
 *   or the indemnity of a meal not provided. Both are gross pay, so they enter the tenth of the paid leave (L3141-25); the benefit enters
 *   the rate of overtime, never an absence's.
 * - step 9D.4: the public holidays an agreement compensates (1979), or 1 May worked: a day of the contract at its average hourly rate
 *   for each one paid once more. A seasonal contract has no end-of-contract indemnity (L1243-10).
 * - step 9E.1: the paid break of an agreement (2216), 5 % of the contract's hours at the base rate, a line of its own: part of the salary of
 *   the month, so that an absence, the leave and the notice count it, but no work - neither overtime nor SMIC of reference; the overtime
 *   and complementary hours have theirs on another line, without their premium.
 * - step 9E.5: a forfait in days of the contract itself (2216): no overtime and no paid break, its SMIC of reference by its days (GeneralReductionFormula).
 * - step 9B.4: the conventional sick pay that guarantees the net (PayslipNetGuarantee), its gross looked for to the cent.
 */
final class PayslipCalculator
{
    public static function calculate(PayslipInput $input): Payslip
    {
        self::refuseOvertimeInDays($input);
        $payslip = PayslipSickPayCap::apply($input, self::run($input), static fn (PayslipInput $input, ?SickPayCut $cut): Payslip => self::run($input, $cut));

        return PayslipNetGuarantee::apply(
            $input,
            $payslip,
            static fn (PayslipInput $input, ?SickPayComplement $complement): Payslip => self::run($input, null, $complement),
            static fn (PayrollItemSpec $spec): array => ['hourly' => self::absenceRate($input)['rate'], 'percent' => self::agreementSickPayShare($spec, $input)['rate']],
        );
    }

    /**
     * Under a modality counted in days (1486's « modalité 3 », step 9C.1) or a forfait in days (2216, step 9E.5), no hour is
     * counted: overtime entered, or an amount forced on its rubrique, is refused with a sentence.
     */
    private static function refuseOvertimeInDays(PayslipInput $input): void
    {
        $modality = $input->agreement?->workingTimeForfaits()?->modality($input->workingTimeModality);
        $forfait = null === $input->employee->forfaitDays ? null : \sprintf('%d jours par an', $input->employee->forfaitDays);
        if (true === $modality?->isInDays()) {
            $forfait = $modality->label;
        }
        if (null === $forfait) {
            return;
        }
        foreach ($input->plan as $spec) {
            $rate = $spec->employeeRate;
            $isOvertime = PayrollRateSource::HourlyRateWithPremium === $rate->getSource()
                || (PayrollRateSource::Agreement === $rate->getSource() && AgreementClauseType::OvertimeBands->value === $rate->getReferenceKey());
            if ($isOvertime && (true !== ($input->variables->quantity($spec->code)?->isZero() ?? true) || null !== $input->adjustments->forcing($spec->code))) {
                throw new \InvalidArgumentException(\sprintf('Rubrique %s : pas d’heures supplémentaires pour un salarié en forfait jours (« %s »). Sa durée du travail se compte en jours ; retirez ces heures.', $spec->code, $forfait));
            }
        }
    }

    /**
     * One run of the engine, with what the cap at the net takes off the conventional sick pay (step 9A.9b), or the
     * complement tried for a guarantee of the net (step 9B.4).
     */
    private static function run(PayslipInput $input, ?SickPayCut $sickPayCut = null, ?SickPayComplement $complement = null): Payslip
    {
        $ordered = self::ordered($input->plan);
        $rows = [];
        $closing = [];
        $adjustments = $input->adjustments;
        $inKind = self::benefitsInKind($ordered, $input);
        $input = self::withMonthlyPay($input, $ordered, $inKind);
        $taken = [];
        foreach ($ordered as $spec) {
            if (PayrollItemKind::Gross !== $spec->kind || !$adjustments->takes($spec, $input->employee->executive)) {
                continue;
            }
            if (PayrollBase::AgreementSeniority === $spec->base || PayrollBase::HolidayBonus === $spec->base || PayrollBase::FixedTermEnd === $spec->base || PayrollBase::LeaveCompensation === $spec->base || PayrollBase::ExtraHoursBreak === $spec->base || $spec->base->isSeveranceGross()) {
                $closing[] = $spec;
                continue;
            }
            $taken[] = $spec;
            $row = self::grossRow($spec, $input, $inKind);
            if (null !== $row) {
                $rows[] = $row;
            }
        }
        $rows = PayslipSickPayCap::cut($ordered, self::adjusted($taken, PayslipPresence::capped($input->plan, $rows), $adjustments), $sickPayCut);
        $rows = PayslipNetGuarantee::complemented($ordered, $rows, $complement);
        // The conventional seniority bonus reads the company's own (1010) as the payslip pays it, the holiday bonus
        // the paid leave pay. The end of the contract reads the month's gross pay: the fixed-term indemnity first, the
        // compensatory leave next (its tenth counts that indemnity, not the holiday bonus), the indemnities of rupture last.
        $outsideTenth = array_map(static fn (PayrollItemSpec $spec): string => $spec->code, array_values(array_filter($ordered, static fn (PayrollItemSpec $spec): bool => $spec->base->isOutsideLeaveTenth())));
        // Paid on all leave pay (1486), the holiday bonus is made again once the compensatory leave is known.
        $bonusAgain = HolidayBonusClause::ALL_LEAVE_PAY === $input->agreement?->holidayBonus()?->paidWith ? [PayrollBase::HolidayBonus] : [];
        foreach ([PayrollBase::ExtraHoursBreak, PayrollBase::AgreementSeniority, PayrollBase::HolidayBonus, PayrollBase::FixedTermEnd, PayrollBase::LeaveCompensation, ...$bonusAgain, PayrollBase::SeveranceSubject, PayrollBase::RetirementDeparture, PayrollBase::EarlyTerminationDamages] as $base) {
            foreach ($closing as $spec) {
                if ($base !== $spec->base) {
                    continue;
                }
                $rows = array_values(array_filter($rows, static fn (PayslipRow $row): bool => $row->code !== $spec->code));
                $soFar = Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, $rows));
                $row = $adjustments->apply($spec, match ($base) {
                    PayrollBase::ExtraHoursBreak => self::extraHoursBreakRow($spec, $input, $rows, $ordered),
                    PayrollBase::AgreementSeniority => self::agreementSeniorityRow($spec, $input, $rows),
                    PayrollBase::HolidayBonus => self::holidayBonusRow($spec, $input, $rows, $ordered),
                    PayrollBase::FixedTermEnd => self::fixedTermRow($spec, $input, $soFar),
                    PayrollBase::LeaveCompensation => self::compensatoryLeaveRow($spec, $input, Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, array_values(array_filter($rows, static fn (PayslipRow $row): bool => !\in_array($row->code, $outsideTenth, true)))))),
                    default => self::severanceGrossRow($spec, $input),
                });
                if (null !== $row) {
                    $rows[] = $row;
                }
            }
        }
        $rows = self::inPlanOrder($ordered, $rows);
        $gross = Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, $rows));
        $notSubject = [];
        foreach ($ordered as $spec) {
            if (PayrollItemKind::NotSubject === $spec->kind && $adjustments->takes($spec, $input->employee->executive)) {
                $row = $adjustments->apply($spec, self::grossRow($spec, $input, $inKind));
                if (null !== $row) {
                    $notSubject[] = $row;
                }
            }
        }
        // The contributions on an indemnity of rupture read what its lines pay, those not subject included (PayslipSeverance::asPaid()).
        $contributions = PayslipContributions::calculate($input, $ordered, $rows, $gross, $notSubject);
        $lines = [...$rows, ...$contributions['rows'], ...$notSubject];
        $net = PayslipNet::calculate($input, $ordered, $lines, $gross, $contributions['overtimePay'], $contributions['reduction'], $contributions['smic'], $contributions['ceiling']);

        return new Payslip([...$lines, ...$net['rows']], $gross, $contributions['reduction'], $net['totals'], $net['yearToDate']);
    }

    /**
     * The month with what the payslip pays besides the base salary for the contract's hours, a value forced by hand included, which
     * the rates of the absences read: the structural overtime (step 9D.2), the paid break (step 9E.1).
     *
     * @param list<PayrollItemSpec> $ordered
     */
    private static function withMonthlyPay(PayslipInput $input, array $ordered, Money $inKind): PayslipInput
    {
        $input = $input->withEmployee($input->employee->under($input->agreement));
        $payOf = static function (PayrollBase $base) use ($input, $ordered, $inKind): Money {
            $pay = Money::zero();
            foreach ($ordered as $spec) {
                if (PayrollItemKind::Gross === $spec->kind && $base === $spec->base && $input->adjustments->takes($spec, $input->employee->executive)) {
                    $pay = $pay->plus($input->adjustments->apply($spec, self::grossRow($spec, $input, $inKind))->employeeAmount ?? Money::zero());
                }
            }

            return $pay;
        };
        if (!$input->employee->structuralHours->isZero()) {
            $input = $input->withEmployee($input->employee->withStructuralPay($payOf(PayrollBase::StructuralHours)));
        }

        return null === $input->agreement?->paidBreak() ? $input : $input->withEmployee($input->employee->withBreakPay($payOf(PayrollBase::PaidBreak)));
    }

    /**
     * The benefits in kind of the month, as the payslip pays them (a value forced by hand included):
     * what the hourly rate of overtime counts besides the salary. Read before the other gross rows,
     * whatever their order in the plan; a benefit in kind is never itself counted in hours.
     *
     * @param list<PayrollItemSpec> $ordered
     */
    private static function benefitsInKind(array $ordered, PayslipInput $input): Money
    {
        $amount = Money::zero();
        foreach ($ordered as $spec) {
            if (PayrollItemKind::Gross !== $spec->kind || !$spec->benefitInKind || !$input->adjustments->takes($spec, $input->employee->executive)) {
                continue;
            }
            $row = $input->adjustments->apply($spec, self::grossRow($spec, $input, Money::zero()));
            if (null !== $row) {
                $amount = $amount->plus($row->employeeAmount);
            }
        }

        return $amount;
    }

    /**
     * @param list<PayrollItemSpec> $plan
     *
     * @return list<PayrollItemSpec> by family, then by their place in it
     */
    private static function ordered(array $plan): array
    {
        $families = array_flip(array_map(static fn (PayrollItemKind $kind): string => $kind->value, PayrollItemKind::cases()));
        usort($plan, static fn (PayrollItemSpec $a, PayrollItemSpec $b): int => [$families[$a->kind->value], $a->sortOrder, $a->code] <=> [$families[$b->kind->value], $b->sortOrder, $b->code]);

        return $plan;
    }

    /**
     * The gross rows once adjusted by hand (step 4.4b), after the absences were capped: what is forced
     * is what the payslip pays.
     *
     * @param list<PayrollItemSpec> $taken the rubriques of gross pay the payslip takes, in the plan's order
     * @param list<PayslipRow>      $rows
     *
     * @return list<PayslipRow>
     */
    private static function adjusted(array $taken, array $rows, PayslipAdjustments $adjustments): array
    {
        if ($adjustments->isEmpty()) {
            return $rows;
        }
        $byCode = [];
        foreach ($rows as $row) {
            $byCode[$row->code] = $row;
        }
        $adjusted = [];
        foreach ($taken as $spec) {
            $row = $adjustments->apply($spec, $byCode[$spec->code] ?? null);
            if (null !== $row) {
                $adjusted[] = $row;
            }
        }

        return $adjusted;
    }

    /**
     * @param list<PayrollItemSpec> $ordered
     * @param list<PayslipRow>      $rows
     *
     * @return list<PayslipRow>
     */
    private static function inPlanOrder(array $ordered, array $rows): array
    {
        $place = array_flip(array_map(static fn (PayrollItemSpec $spec): string => $spec->code, $ordered));
        usort($rows, static fn (PayslipRow $a, PayslipRow $b): int => ($place[$a->code] ?? 0) <=> ($place[$b->code] ?? 0));

        return $rows;
    }

    /** @param Money $inKind the month's benefits in kind, counted in the hourly rate of overtime */
    private static function grossRow(PayrollItemSpec $spec, PayslipInput $input, Money $inKind): ?PayslipRow
    {
        $employee = $input->employee;
        $variables = $input->variables;

        switch ($spec->base) {
            case PayrollBase::ContractHours:
                $rate = self::hourlyRate($spec, $input, $inKind);
                if (PayrollRateSource::HourlyRate === $spec->employeeRate->getSource()) {
                    // Mensualisation: the salary of the contract, whatever the hourly rate rounds to.
                    return self::row($spec, $employee->baseHours(), PayslipUnit::Hours, $rate['rate'], PayslipUnit::EurosPerHour, $employee->baseSalary, new PayslipExplanation(
                        \sprintf('Salaire mensualisé : %s pour %s (%s × %s)', FrenchFormat::amountInEuros($employee->baseSalary), PayslipUnit::Hours->format($employee->baseHours()), PayslipUnit::Hours->format($employee->baseHours()), PayslipUnit::EurosPerHour->format($rate['rate'])),
                        'Horaire mensuel du contrat : '.PayslipUnit::Hours->format($employee->monthlyHours).($employee->structuralHours->isZero() ? '.' : \sprintf(', dont %s supplémentaires structurelles, payées sur leur ligne.', PayslipUnit::Hours->format($employee->structuralHours))),
                        $rate['origin'],
                        $rate['source'],
                    ));
                }

                return self::times($spec, $employee->baseHours(), PayslipUnit::Hours, 'Horaire mensuel du contrat.', $rate['rate'], PayslipUnit::EurosPerHour, $rate['origin'], $rate['source']);

            case PayrollBase::StructuralHours:
                return $employee->structuralHours->isZero() ? null : self::agreementOvertimeRow($spec, $input, $employee->structuralHours, $inKind);

            case PayrollBase::PaidBreak:
                return self::breakRow($spec, $input, $employee->monthlyHours, 'du contrat');

            case PayrollBase::EnteredHours:
                $hours = $variables->quantity($spec->code);
                if (null === $hours) {
                    return null;
                }
                $conventional = PayrollRateSource::Agreement === $spec->employeeRate->getSource();
                if ($conventional && AgreementClauseType::OvertimeBands->value === $spec->employeeRate->getReferenceKey()) {
                    return self::agreementOvertimeRow($spec, $input, $hours, $inKind);
                }
                if ($conventional) {
                    return self::publicHolidayRow($spec, $input, $hours);
                }
                $rate = PayslipPresence::isAbsence($spec) ? self::absenceRate($input) : self::hourlyRate($spec, $input, $inKind);

                return self::times($spec, $hours, PayslipUnit::Hours, 'Heures saisies dans les éléments du mois.', $rate['rate'], PayslipUnit::EurosPerHour, $rate['origin'], $rate['source']);

            case PayrollBase::BaseSalary:
                $percent = self::percent($spec, $input);
                if (null === $percent) {
                    return null;
                }

                return self::times($spec, $employee->baseSalary->toDecimal(), PayslipUnit::Euros, 'Salaire de base du contrat.', $percent['rate'], PayslipUnit::Percent, $percent['origin'], $percent['source']);

            case PayrollBase::EnteredCount:
                $count = $variables->quantity($spec->code);
                if (null === $count) {
                    return null;
                }
                $price = self::unitPrice($spec, $input);

                return null === $price ? null : self::times($spec, $count, PayslipUnit::Count, 'Nombre saisi dans les éléments du mois.', $price['rate'], PayslipUnit::EurosPerUnit, $price['origin'], $price['source']);

            case PayrollBase::EnteredAmount:
                $amount = $variables->amount($spec->code);
                if (null === $amount) {
                    return null;
                }
                $signed = $spec->subtracts ? $amount->negated() : $amount;

                return self::row($spec, null, null, null, null, $signed, new PayslipExplanation(
                    'Montant saisi : '.FrenchFormat::amountInEuros($amount),
                    'Montant saisi dans les éléments du mois.',
                    'Sans taux : la rubrique est un montant.',
                ));

            case PayrollBase::AnnualBonus:
                return self::annualBonusRow($spec, $input);

            case PayrollBase::PublicHolidayDays:
                return self::publicHolidayDaysRow($spec, $input);

            case PayrollBase::PaidLeaveHours:
                $leave = $variables->paidLeave;
                if (null === $leave || $leave->hours->isZero()) {
                    return null;
                }
                $rate = PayrollRateSource::HourlyRate === $spec->employeeRate->getSource() ? self::absenceRate($input) : self::hourlyRate($spec, $input, $inKind);

                return self::times($spec, $leave->hours, PayslipUnit::Hours, 'Heures de congés payés prises dans le mois.', $rate['rate'], PayslipUnit::EurosPerHour, $rate['origin'], $rate['source']);

            case PayrollBase::PaidLeavePay:
                return null === $variables->paidLeave ? null : self::paidLeavePay($spec, $input, $variables->paidLeave);

            case PayrollBase::EntryExitDays:
                return self::entryExitRow($spec, $input);

            case PayrollBase::SickPay:
                $hours = $variables->quantity($spec->code);

                return null === $hours ? null : self::sickPayRow($spec, $input, $hours);

            case PayrollBase::NoticePay:
                return self::noticeRow($spec, $input);

            case PayrollBase::Dismissal:
            case PayrollBase::ConventionalBreak:
            case PayrollBase::MandatoryRetirement:
                return self::severanceRow($spec, $input);

            default:
                throw new \LogicException(\sprintf('Rubrique %s : un élément de brut ne repose pas sur « %s ».', $spec->code, $spec->base->label()));
        }
    }

    /**
     * The pay of the paid leave taken: the better of the salary kept - the hours at the rate of the payslip's
     * absences (absenceRate()), what they take off the salary - and the tenth of the reference period's gross
     * pay for the days taken out of the days acquired. The compensatory indemnity (`$month`) takes nothing off
     * the salary: its hours stay at the contract's average rate.
     */
    private static function paidLeavePay(PayrollItemSpec $spec, PayslipInput $input, PaidLeave $leave, ?Money $month = null): PayslipRow
    {
        $absence = null === $month ? self::absenceRate($input) : ['rate' => $input->employee->averageRate(), 'origin' => self::averageRateOrigin($input->employee)];
        $hourly = $absence['rate'];
        $kept = PayslipUnit::EurosPerHour->times($leave->hours, $hourly);
        $tenth = self::percent($spec, $input) ?? throw new \LogicException(\sprintf('Rubrique %s : la règle du dixième n’a pas de taux.', $spec->code));
        // The compensatory indemnity's reference adds the last month's gross pay to the months before it.
        $reference = null === $month ? $leave->referenceGross : $leave->referenceGross->plus($month);
        $share = $reference->toDecimal()->multipliedBy($leave->daysTaken)->dividedBy($leave->daysAcquired, 2, RoundingMode::HalfUp);
        $tenthPay = PayslipUnit::Percent->times($share, $tenth['rate']);
        $days = null === $month ? 'jours pris' : 'jours restants';
        $referenceText = null === $month
            ? PayslipUnit::Euros->format($reference->toDecimal())
            : \sprintf('(%s + %s du dernier mois)', PayslipUnit::Euros->format($leave->referenceGross->toDecimal()), PayslipUnit::Euros->format($month->toDecimal()));

        $keptText = \sprintf('Maintien de salaire : %s × %s = %s', PayslipUnit::Hours->format($leave->hours), PayslipUnit::EurosPerHour->format($hourly), PayslipUnit::Euros->format($kept));
        $tenthText = \sprintf('Dixième : %s × %s ÷ %s jours acquis = %s ; × %s = %s', $referenceText, FrenchFormat::number($leave->daysTaken).' '.$days, FrenchFormat::number($leave->daysAcquired), PayslipUnit::Euros->format($share), PayslipUnit::Percent->format($tenth['rate']), PayslipUnit::Euros->format($tenthPay));
        $notes = [$keptText.'.', $tenthText.'.', 'Le plus favorable des deux est versé.'];
        if (null !== $month) {
            $notes[] = 'La période de référence comprend le dernier mois, indemnité de fin de contrat comprise.';
        }

        if ($tenthPay->isGreaterThan($kept)) {
            return self::row($spec, $share, PayslipUnit::Euros, $tenth['rate'], PayslipUnit::Percent, Money::euros($tenthPay), new PayslipExplanation(
                self::formula($share, PayslipUnit::Euros, $tenth['rate'], PayslipUnit::Percent, $tenthPay),
                \sprintf('Rémunération brute de la période de référence (%s) pour %s %s sur %s acquis.', PayslipUnit::Euros->format($reference->toDecimal()), FrenchFormat::number($leave->daysTaken), $days, FrenchFormat::number($leave->daysAcquired)),
                'Règle du dixième : '.$tenth['origin'],
                $tenth['source'],
                $notes,
            ));
        }

        return self::row($spec, $leave->hours, PayslipUnit::Hours, $hourly, PayslipUnit::EurosPerHour, Money::euros($kept), new PayslipExplanation(
            self::formula($leave->hours, PayslipUnit::Hours, $hourly, PayslipUnit::EurosPerHour, $kept),
            null === $month ? 'Heures de congés payés prises dans le mois : le salaire qu’elles auraient payé est maintenu.' : 'Heures que représentent les jours de congés acquis et non pris : le salaire qu’elles auraient payé.',
            $absence['origin'],
            $tenth['source'],
            $notes,
        ));
    }

    /**
     * The days of the month outside the contract, taken off at the calendar day's rate - the salary over
     * the days of the month, four decimals as the hourly rate (DECISIONS 4.3d). None in a whole month.
     */
    private static function entryExitRow(PayrollItemSpec $spec, PayslipInput $input): ?PayslipRow
    {
        $month = PayslipMonth::of($input);
        if ($month->isComplete()) {
            return null;
        }
        $employee = $input->employee;
        $days = BigDecimal::of($month->outsideDays());
        $daily = $employee->monthlySalary()->toDecimal()->dividedBy($month->days, 4, RoundingMode::HalfUp);
        $amount = PayslipUnit::EurosPerUnit->times($days, $daily);
        $period = [];
        if ($month->from > $month->first) {
            $period[] = \sprintf('entrée le %s', FrenchFormat::date($month->from));
        }
        if ($month->to < $month->last) {
            $period[] = \sprintf('dernier jour le %s', FrenchFormat::date($month->to));
        }

        return self::row($spec, $days, PayslipUnit::Days, $daily, PayslipUnit::EurosPerUnit, Money::euros($amount)->negated(), new PayslipExplanation(
            self::formula($days, PayslipUnit::Days, $daily, PayslipUnit::EurosPerUnit, $amount).', en déduction',
            \sprintf('Jours calendaires du mois hors contrat (%s) : %d jours sur %d, le contrat en couvre %d.', implode(', ', $period), $month->outsideDays(), $month->days, $month->presentDays),
            \sprintf('Taux journalier : salaire du contrat%s ÷ jours du mois = %s ÷ %d = %s.', self::withStructuralPay($employee), FrenchFormat::amountInEuros($employee->monthlySalary()), $month->days, PayslipUnit::EurosPerUnit->format($daily)),
        ));
    }

    /**
     * The end-of-contract indemnity of a fixed-term contract reaching its term (L1243-8 of the code du
     * travail, service-public F803): its rate on the contract's gross pay - the months before, entered on
     * the rubrique, and this month's, before the indemnities. Also due to a contract the employer broke early
     * outside the cases the law allows (L1243-4, step 4.8a); none for any other end (an early termination by the
     * employee or for a serious misconduct, the trial period), nor before the last month, nor to a seasonal contract (L1243-10, 1°).
     */
    private static function fixedTermRow(PayrollItemSpec $spec, PayslipInput $input, Money $month): ?PayslipRow
    {
        $employee = $input->employee;
        $due = ExitReason::FixedTermEnd === $employee->exitReason
            || (ExitReason::EarlyTermination === $employee->exitReason && ExitGround::EmployerInitiative === $employee->exitGround);
        if (!$due || $employee->isSeasonal() || !PayslipSeverance::endsThisMonth($input)) {
            return null;
        }
        $rate = self::percent($spec, $input) ?? throw new \LogicException(\sprintf('Rubrique %s : l’indemnité de fin de contrat n’a pas de taux.', $spec->code));
        $before = $input->variables->amount($spec->code) ?? Money::zero();
        $base = $before->plus($month)->toDecimal();

        return self::times($spec, $base, PayslipUnit::Euros, \sprintf('Rémunération brute du contrat : %s des mois précédents (saisis) + %s du dernier mois, avant les indemnités = %s.', FrenchFormat::amountInEuros($before), FrenchFormat::amountInEuros($month), PayslipUnit::Euros->format($base)), $rate['rate'], PayslipUnit::Percent, $rate['origin'].' Due au terme du contrat, et à une rupture anticipée à l’initiative de l’employeur hors faute grave, force majeure ou inaptitude ; ni à une autre rupture anticipée, ni pendant la période d’essai, ni si le salarié refuse un CDI proposé (retirez alors la ligne).', $rate['source']);
    }

    /**
     * The conventional seniority bonus (step 9A.6, AgreementSeniority): the grid's amount at the employee's level and
     * seniority on the payslip's day, prorated on a part-time contract's hours; in mode `minimum`, only what the
     * company's own bonus (1010, as this payslip pays it) leaves to complete - « Complément de prime d’ancienneté
     * conventionnelle » - and nothing when it covers it. None without an agreement, a level, a day of hire, or a
     * threshold reached. The form in points (787) has its own line: AgreementSeniorityBonus.
     *
     * @param list<PayslipRow> $rows the gross rows already made, adjusted by hand
     */
    private static function agreementSeniorityRow(PayrollItemSpec $spec, PayslipInput $input, array $rows): ?PayslipRow
    {
        $employee = $input->employee;
        $clause = $input->agreement?->seniorityBonus();
        if (null === $input->agreement || null === $clause || null === $employee->hiredOn) {
            return null;
        }
        $company = Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, array_values(array_filter($rows, static fn (PayslipRow $row): bool => AgreementSeniority::COMPANY_BONUS === $row->code))));
        $bonus = AgreementSeniorityBonus::wholeMonth($input, $company);
        if (null === $bonus || !$bonus->due->isPositive()) {
            return null;
        }
        if ($clause->isPointMultiple()) {
            return AgreementSeniorityBonus::pointsRow($spec, $input, $bonus, $rows);
        }
        $grid = \sprintf('Grille au niveau %s à %d ans : %s pour %s', $bonus->level, (int) $bonus->threshold, FrenchFormat::amountInEuros($bonus->fullTime), PayslipUnit::Hours->format($clause->referenceHours));
        $conventional = $bonus->prorated
            ? \sprintf('%s × %s ÷ %s = %s', FrenchFormat::amountInEuros($bonus->fullTime), PayslipUnit::Hours->format($employee->monthlyHours), PayslipUnit::Hours->format($clause->referenceHours), FrenchFormat::amountInEuros($bonus->amount))
            : FrenchFormat::amountInEuros($bonus->amount);
        $formula = $bonus->isComplement()
            ? \sprintf('%s conventionnels − %s de prime d’entreprise (%s) = %s', $conventional, FrenchFormat::amountInEuros($bonus->company), AgreementSeniority::COMPANY_BONUS, FrenchFormat::amountInEuros($bonus->due))
            : 'Prime conventionnelle : '.$conventional;
        $notes = [$grid.'.'];
        if ($bonus->prorated) {
            $notes[] = 'Temps partiel : le montant de la grille au prorata des heures du contrat.';
        }
        if ($bonus->isComplement()) {
            $notes[] = 'La prime d’ancienneté de l’entreprise en tient lieu jusqu’à son montant : la convention paie le complément.';
        }

        return new PayslipRow($spec->code, $bonus->isComplement() ? 'Complément de prime d’ancienneté conventionnelle' : $spec->label, $spec->kind, null, null, null, null, $bonus->due, new PayslipExplanation(
            $formula,
            \sprintf('Ancienneté depuis l’embauche le %s : %d ans au %s ; dernier seuil atteint : %d ans.', FrenchFormat::date($employee->hiredOn), $bonus->years, FrenchFormat::date($input->agreement->day), (int) $bonus->threshold),
            \sprintf('Sans taux : montant mensuel de la grille de la convention collective (IDCC %s) au niveau %s, pour %s.', $input->agreement->idcc, $bonus->level, PayslipUnit::Hours->format($clause->referenceHours)),
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::SeniorityBonus), null),
            $notes,
        ));
    }

    /**
     * The holiday bonus (step 9A.7, form `percent_of_leave_pay`): the clause's rate of the paid leave pay of the payslip -
     * with `paid_with: leave_taken`, the pay of the leave taken in the month (the rubriques « Congés payés : maintien ou
     * dixième », as the payslip pays them), never the compensatory indemnity; with `all_leave_pay` (1486, step 9C.1), the
     * compensatory indemnity too. Subject to contributions like a salary; the
     * tenth of the paid leave does not count it. None without the clause or without leave paid in the month.
     *
     * @param list<PayslipRow>      $rows    the gross rows already made, adjusted by hand
     * @param list<PayrollItemSpec> $ordered the plan
     */
    private static function holidayBonusRow(PayrollItemSpec $spec, PayslipInput $input, array $rows, array $ordered): ?PayslipRow
    {
        $clause = $input->agreement?->holidayBonus();
        if (null === $input->agreement || null === $clause) {
            return null;
        }
        $all = HolidayBonusClause::ALL_LEAVE_PAY === $clause->paidWith;
        $bases = $all ? [PayrollBase::PaidLeavePay, PayrollBase::LeaveCompensation] : [PayrollBase::PaidLeavePay];
        $leaveCodes = array_map(static fn (PayrollItemSpec $leave): string => $leave->code, array_values(array_filter($ordered, static fn (PayrollItemSpec $leave): bool => PayrollItemKind::Gross === $leave->kind && \in_array($leave->base, $bases, true))));
        $leaveRows = array_values(array_filter($rows, static fn (PayslipRow $row): bool => \in_array($row->code, $leaveCodes, true)));
        $leavePay = Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, $leaveRows));
        if (!$leavePay->isPositive()) {
            return null;
        }
        $percent = $clause->rate->multipliedBy(100)->strippedOfTrailingZeros();
        $amount = PayslipUnit::Percent->times($leavePay->toDecimal(), $percent);

        return self::row($spec, $leavePay->toDecimal(), PayslipUnit::Euros, $percent, PayslipUnit::Percent, Money::euros($amount), new PayslipExplanation(
            self::formula($leavePay->toDecimal(), PayslipUnit::Euros, $percent, PayslipUnit::Percent, $amount),
            \sprintf('Indemnité de congés payés du bulletin (rubrique%s %s) : %s.', \count($leaveRows) > 1 ? 's' : '', implode(', ', array_map(static fn (PayslipRow $row): string => $row->code, $leaveRows)), FrenchFormat::amountInEuros($leavePay)),
            \sprintf('Taux de la convention collective (IDCC %s) : %s de l’indemnité de congés payés, %s.', $input->agreement->idcc, PayslipUnit::Percent->format($percent), $all ? 'indemnité compensatrice comprise' : 'versée avec les congés pris'),
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::HolidayBonus), null),
            ['Soumise à cotisations comme un salaire ; versée sur les congés eux-mêmes, elle n’entre pas dans le dixième des congés payés.'],
        ));
    }

    /**
     * The annual bonus of the agreement (step 9E.3; 2216, art. 3.6): in the month of payment, the clause's rate of a month of
     * base pay (AgreementAnnualBonus), the paid break counted when the payslip pays one - or, when the absences entered go beyond
     * the days the text leaves aside, the twelfth of the base pay of the twelve months, entered too. Subject to contributions
     * like a salary, out of the tenth of the paid leave and of the SMIC of reference.
     */
    private static function annualBonusRow(PayrollItemSpec $spec, PayslipInput $input): ?PayslipRow
    {
        $bonus = $input->annualBonus;
        if (null === $input->agreement || null === $bonus) {
            return null;
        }
        $clause = $bonus->clause;
        $absent = $input->variables->quantity($spec->code) ?? BigDecimal::zero();
        $days = FrenchFormat::number($absent);
        $source = PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::AnnualBonus), null);
        $notes = ['Prime d’une fois par an : elle entre dans le brut, pas dans le dixième des congés payés ni dans le SMIC de référence de la réduction générale.'];
        if (null !== $bonus->until) {
            $entered = $input->variables->amount($spec->code);
            $period = \sprintf('du %s au %s', FrenchFormat::date($bonus->reference), FrenchFormat::date($bonus->until));
            $twelfth = Money::euros(($entered ?? $bonus->base)->toDecimal()->dividedBy(12, 2, RoundingMode::HalfUp));

            return self::times($spec, $twelfth->toDecimal(), PayslipUnit::Euros, \sprintf('Brut de base %s, %s : %s ÷ 12.', $period, null === $entered ? 'd’après la fiche, par jours calendaires' : 'saisi dans les éléments du mois', FrenchFormat::amountInEuros($entered ?? $bonus->base)), BigDecimal::of(100), PayslipUnit::Percent, \sprintf('Convention collective (IDCC %s) : le contrat se termine avant le versement pour un motif qui garde la prime, due au prorata (un douzième du brut de base de la période de référence).', $input->agreement->idcc), $source, notes: $notes);
        }
        if ($absent->isGreaterThan($clause->neutralDays)) {
            $year = $input->variables->amount($spec->code) ?? throw new \InvalidArgumentException(\sprintf('Prime annuelle : avec %s jours d’absence, plus que les %d de la convention, elle est le douzième du brut de base des douze mois, à saisir dans les éléments du mois.', $days, $clause->neutralDays));
            $twelfth = Money::euros($year->toDecimal()->dividedBy(12, 2, RoundingMode::HalfUp));

            return self::times($spec, $twelfth->toDecimal(), PayslipUnit::Euros, \sprintf('Brut de base des douze mois avant le versement : %s ÷ 12.', FrenchFormat::amountInEuros($year)), BigDecimal::of(100), PayslipUnit::Percent, \sprintf('Convention collective (IDCC %s) : %s jours d’absence non neutres dépassent les %d admis, la prime est ce douzième.', $input->agreement->idcc, $days, $clause->neutralDays), $source, notes: $notes);
        }
        $breaks = $input->employee->breakPay->isPositive();
        $percent = $clause->rate->multipliedBy(100)->strippedOfTrailingZeros();
        $reference = FrenchFormat::ofPeriod($bonus->reference);

        return self::times(
            $spec,
            ($breaks ? $bonus->month() : $bonus->base)->toDecimal(),
            PayslipUnit::Euros,
            (null === $bonus->averageHours ? 'Salaire de base '.$reference : \sprintf('Temps partiel, %s par mois en moyenne sur les douze mois avant le versement, au taux horaire %s', PayslipUnit::Hours->format($bonus->averageHours), $reference))
                .($breaks ? \sprintf(' : %s, et son temps de pause : %s.', FrenchFormat::amountInEuros($bonus->base), FrenchFormat::amountInEuros($bonus->break)) : \sprintf(' : %s.', FrenchFormat::amountInEuros($bonus->base))),
            $percent,
            PayslipUnit::Percent,
            \sprintf('Convention collective (IDCC %s) : %s du salaire mensuel de base, après %d mois d’ancienneté.', $input->agreement->idcc, PayslipUnit::Percent->format($percent), $clause->seniorityMonths),
            $source,
            notes: $absent->isZero() ? $notes : [\sprintf('%s jours d’absence saisis, dans les %d que la convention laisse de côté.', $days, $clause->neutralDays), ...$notes],
        );
    }

    /**
     * The premium of the hours worked on a public holiday (step 9A.7, clause `public_holidays`): the hours entered at the
     * contract's hourly rate (« taux horaire habituel ») times the clause's premium, four decimals - the premium alone,
     * the hours themselves being paid by the salary. Which hours are also overtime is not read here: the clause says
     * whether the two premiums add up, and the line's note says it. None without the clause, nor for a clause without a premium
     * (1979's guaranteed days).
     */
    private static function publicHolidayRow(PayrollItemSpec $spec, PayslipInput $input, BigDecimal $hours): ?PayslipRow
    {
        $clause = $input->agreement?->publicHolidays();
        $premium = $clause?->workedPremiumRate;
        if (null === $input->agreement || null === $clause || null === $premium) {
            return null;
        }
        $hourly = $input->employee->hourlyRate();
        $percent = $premium->multipliedBy(100)->strippedOfTrailingZeros();
        $rate = $hourly->multipliedBy($premium)->toScale(4, RoundingMode::HalfUp);
        $amount = PayslipUnit::EurosPerHour->times($hours, $rate);
        $days = array_map(static fn (string $day): string => match ($day) {
            'holiday_on_working_day_exceptional' => 'un jour férié travaillé exceptionnellement',
            'holiday_on_rest_day' => 'un jour férié tombant un jour de repos',
            default => $day,
        }, $clause->appliesTo);
        $notes = ['Heures majorées par la convention : '.implode(' ; ', $days).'.'];
        $notes[] = $clause->cumulativeWithOvertime
            ? 'La majoration se cumule avec celle des heures supplémentaires.'
            : 'Pas de cumul avec la majoration des heures supplémentaires : une heure du jour férié qui serait aussi une heure supplémentaire ne reçoit que la plus forte. Le 1er mai suit le régime légal (article L3133-6 du code du travail).';

        return self::row($spec, $hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, Money::euros($amount), new PayslipExplanation(
            self::formula($hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, $amount),
            'Heures travaillées un jour férié, saisies dans les éléments du mois.',
            \sprintf('%s × %s (majoration de la convention collective, IDCC %s) = %s.', self::contractRateOrigin($input->employee), PayslipUnit::Percent->format($percent), $input->agreement->idcc, PayslipUnit::EurosPerHour->format($rate)),
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::PublicHolidays), null),
            $notes,
        ));
    }

    /**
     * The public holidays paid once more (step 9D.4, clause `public_holidays` with guaranteed days): for each one entered so and that
     * the employee's rights allow (PublicHolidayRights), a day of the contract's hours at its average rate, structural overtime
     * included, benefits in kind left out (art. 26.1). A rest given instead is not a line. None without such a day.
     */
    private static function publicHolidayDaysRow(PayrollItemSpec $spec, PayslipInput $input): ?PayslipRow
    {
        $employee = $input->employee;
        $rights = PublicHolidayRights::of($input->agreement?->publicHolidays(), $employee);
        if (null === $input->agreement || null === $rights) {
            return null;
        }
        $notes = [];
        $entries = $input->variables->publicHolidays;
        ksort($entries);
        foreach ($entries as $date => $entry) {
            $day = new \DateTimeImmutable($date);
            if ($entry->paysDay() && \in_array($entry, $rights->choices($day), true)) {
                $notes[] = \sprintf('%s : %s.', FrenchFormat::date($day), $rights->reason($day, $entry));
            }
        }
        if ([] === $notes) {
            return null;
        }
        $days = \count($notes);
        $daily = SickPayMonth::dailyHours($employee->monthlyHours);
        $hours = $daily->multipliedBy($days);
        $rate = $employee->averageRate();
        $amount = PayslipUnit::EurosPerHour->times($hours, $rate);
        $notes[] = 'S’ajoute au salaire du mois, qui paie déjà la journée. Les avantages en nature n’y entrent pas.';

        return self::row($spec, $hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, Money::euros($amount), new PayslipExplanation(
            self::formula($hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, $amount),
            \sprintf('%d jour%s férié%s payé%s en plus × %s, la journée du contrat (horaire mensuel × 12 ÷ 52 ÷ 5).', $days, $days > 1 ? 's' : '', $days > 1 ? 's' : '', $days > 1 ? 's' : '', PayslipUnit::Hours->format($daily)),
            self::averageRateOrigin($employee),
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::PublicHolidays), null),
            $notes,
        ));
    }

    /**
     * The paid break of so many hours of work (step 9E.1, clause `paid_break`), at the hourly rate of the contract; none without the
     * clause, nor under a forfait in days, whose hours of work nobody counts (step 9E.5).
     */
    private static function breakRow(PayrollItemSpec $spec, PayslipInput $input, BigDecimal $worked, string $which): ?PayslipRow
    {
        $clause = $input->agreement?->paidBreak();
        $hours = $clause?->hoursOf($worked);
        if (null === $input->agreement || null === $clause || null === $hours || $hours->isZero() || null !== $input->employee->forfaitDays) {
            return null;
        }

        return self::times(
            $spec,
            $hours,
            PayslipUnit::Hours,
            \sprintf('Pause payée : %s × %s, les heures %s. Convention collective, IDCC %s.', PayslipUnit::Percent->format($clause->rate->multipliedBy(100)->strippedOfTrailingZeros()), PayslipUnit::Hours->format($worked), $which, $input->agreement->idcc),
            $input->employee->hourlyRate(),
            PayslipUnit::EurosPerHour,
            self::contractRateOrigin($input->employee).'. La pause n’est pas du travail effectif : elle n’a pas de majoration et ne compte ni dans les heures supplémentaires ni dans le SMIC de référence.',
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::PaidBreak), null),
        );
    }

    /**
     * The break of the hours the payslip pays on top of the contract's, as its lines count them: overtime and complementary
     * hours are work, so they have one too (step 9E.1).
     *
     * @param list<PayslipRow>      $rows
     * @param list<PayrollItemSpec> $ordered
     */
    private static function extraHoursBreakRow(PayrollItemSpec $spec, PayslipInput $input, array $rows, array $ordered): ?PayslipRow
    {
        $codes = array_map(static fn (PayrollItemSpec $item): string => $item->code, array_filter($ordered, static fn (PayrollItemSpec $item): bool => FiledHours::Overtime === FiledHours::of($item)));
        $worked = BigDecimal::zero();
        foreach ($rows as $row) {
            if (null !== $row->base && \in_array($row->code, $codes, true)) {
                $worked = $worked->plus($row->base);
            }
        }

        return self::breakRow($spec, $input, $worked, 'supplémentaires et complémentaires');
    }

    /**
     * The overtime of a band of the convention's own (step 9B.5b, clause `overtime_bands`): the hours entered, or the
     * contract's structural ones (step 9D.2), at the hourly rate that counts the month's benefits in kind, raised by the band's premium - the legal overtime's formula with
     * another premium. None without the band.
     */
    private static function agreementOvertimeRow(PayrollItemSpec $spec, PayslipInput $input, BigDecimal $hours, Money $inKind): ?PayslipRow
    {
        $path = $spec->employeeRate->getReferencePath();
        $clause = $input->agreement?->overtimeBands();
        $premium = $clause?->rateOf($path);
        if (null === $input->agreement || null === $clause || null === $premium) {
            return null;
        }
        $percent = $premium->multipliedBy(100)->strippedOfTrailingZeros();
        [$hourly, $origin] = self::premiumBase($input->employee, $inKind);
        $rate = $hourly->multipliedBy($premium->plus(1))->toScale(4, RoundingMode::HalfUp);
        $amount = PayslipUnit::EurosPerHour->times($hours, $rate);
        ['from' => $from, 'to' => $to] = $clause->own[(string) $path];
        $structural = PayrollBase::StructuralHours === $spec->base;
        $notes = [$structural ? \sprintf('Durée collective de %s heures par semaine : les heures au-delà de la 35e sont supplémentaires chaque semaine, donc payées chaque mois.', FrenchFormat::number($clause->collectiveWeeklyHours)) : (null === $to ? \sprintf('Heures de chaque semaine à partir de la %de.', $from) : \sprintf('Heures de la %de à la %de de chaque semaine%s.', $from, $to, null === $clause->lastHour() ? '' : ' ; au-delà, le taux légal'))];
        if ($clause->paidOnWrittenAgreement) {
            $notes[] = 'La convention les remplace par un repos, sauf accord écrit entre l’employeur et le salarié : elles sont payées ici au titre de cet accord.';
        }

        return self::row($spec, $hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, Money::euros($amount), new PayslipExplanation(
            self::formula($hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, $amount),
            $structural ? \sprintf('Heures supplémentaires comprises dans l’horaire du contrat : %s − %s.', PayslipUnit::Hours->format($input->employee->monthlyHours), PayslipUnit::Hours->format($input->employee->baseHours())) : 'Heures saisies dans les éléments du mois.',
            \sprintf('%s majoré de %s : %s × (1 + %s) = %s. Majoration de la convention collective, IDCC %s.', $origin, PayslipUnit::Percent->format($percent), PayslipUnit::EurosPerHour->format($hourly), PayslipUnit::Percent->format($percent), PayslipUnit::EurosPerHour->format($rate), $input->agreement->idcc),
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::OvertimeBands), $path),
            $notes,
        ));
    }

    /**
     * The compensatory paid leave indemnity: the paid leave's rule on the days acquired and not taken,
     * whose tenth counts the last month's gross pay.
     */
    private static function compensatoryLeaveRow(PayrollItemSpec $spec, PayslipInput $input, Money $month): ?PayslipRow
    {
        $leave = $input->variables->compensatoryLeave;

        return null === $leave ? null : self::paidLeavePay($spec, $input, $leave, $month);
    }

    /**
     * An indemnity of rupture among the items not subject: its part exempt from contributions (the whole of it
     * within the limits); its explanation carries its regime.
     */
    private static function severanceRow(PayrollItemSpec $spec, PayslipInput $input): ?PayslipRow
    {
        $severance = PayslipSeverance::of($input);
        if (null === $severance || $severance->base !== $spec->base || $severance->socialExempt->isZero()) {
            return null;
        }
        $agreed = PayrollBase::Dismissal !== $spec->base && !$severance->amount->equals($severance->floor);
        $named = null === $severance->clauseKey ? 'légale' : 'conventionnelle';
        $whole = ($agreed ? 'Indemnité convenue : '.FrenchFormat::amountInEuros($severance->amount).', au moins l’indemnité '.$named.' ('.FrenchFormat::amountInEuros($severance->floor).')' : 'Indemnité '.$named.' : '.FrenchFormat::amountInEuros($severance->amount));
        $split = $severance->subjectPart()->isZero() ? '' : \sprintf(' ; part exonérée de cotisations %s, le reste (%s) au brut', FrenchFormat::amountInEuros($severance->socialExempt), FrenchFormat::amountInEuros($severance->subjectPart()));

        return self::row($spec, null, null, null, null, $severance->socialExempt, new PayslipExplanation(
            $whole.$split,
            $severance->legalText,
            'Sans taux : versée hors du brut pour sa part exonérée de cotisations ; son régime est dans les notes.',
            $severance->sourceIn($input),
            $severance->notes,
        ));
    }

    /**
     * An item of gross pay an indemnity of rupture pays (step 4.8a): the part subject to contributions of a
     * dismissal's, a conventional termination's or a mise à la retraite's, or the whole of a voluntary
     * retirement's or of the damages of a fixed-term contract broken early.
     */
    private static function severanceGrossRow(PayrollItemSpec $spec, PayslipInput $input): ?PayslipRow
    {
        $severance = PayslipSeverance::of($input);
        if (null === $severance) {
            return null;
        }
        $amount = match ($spec->base) {
            PayrollBase::SeveranceSubject => $severance->base->isSeveranceExempt() ? $severance->subjectPart() : Money::zero(),
            default => $severance->base === $spec->base ? $severance->amount : Money::zero(),
        };
        if ($amount->isZero()) {
            return null;
        }
        $formula = PayrollBase::SeveranceSubject === $spec->base
            ? \sprintf('%s − %s exonérés = %s soumis à cotisations', FrenchFormat::amountInEuros($severance->amount), FrenchFormat::amountInEuros($severance->socialExempt), FrenchFormat::amountInEuros($amount))
            : $severance->base->label().' : '.FrenchFormat::amountInEuros($amount);

        // A voluntary retirement is months of a salary: its line has a base and a rate one may force (step 9B.10b).
        $salary = null === $severance->months ? null : $severance->salary?->toDecimal();

        return self::row($spec, $salary, null === $salary ? null : PayslipUnit::Euros, null === $salary ? null : $severance->months, null === $salary ? null : PayslipUnit::Count, $amount, new PayslipExplanation(
            $formula,
            $severance->legalText,
            (null === $salary ? 'Sans taux' : 'Taux : le nombre de mois de salaire').' : soumise aux cotisations comme un salaire ; la CSG et la CRDS sans abattement, sur leur rubrique.',
            $severance->sourceIn($input),
            $severance->notes,
        ));
    }

    /**
     * The notice the employer waived and pays (L1234-5, step 4.8a): the calendar days of the month from the day
     * it was waived to the contract's last day (the notice's end), at the calendar day's rate - salary over the
     * days of the month, four decimals as 1230 -, taken off the salary on the rubrique that subtracts and paid
     * back as the compensatory indemnity on the other. None without a waiver, nor for a misconduct.
     */
    private static function noticeRow(PayrollItemSpec $spec, PayslipInput $input): ?PayslipRow
    {
        $employee = $input->employee;
        $from = $employee->noticeWaivedFrom?->setTime(0, 0);
        $last = $employee->leavesOn?->setTime(0, 0);
        if (null === $from || null === $last || !(bool) $employee->exitReason?->mayWaiveNotice() || true === $employee->exitGround?->isMisconduct()) {
            return null;
        }
        $month = PayslipMonth::of($input);
        $start = $from > $month->first ? $from : $month->first;
        $end = $last < $month->last ? $last : $month->last;
        if ($start > $end) {
            return null;
        }
        $days = BigDecimal::of((int) $start->diff($end)->days + 1);
        $daily = $employee->monthlySalary()->toDecimal()->dividedBy($month->days, 4, RoundingMode::HalfUp);
        $amount = PayslipUnit::EurosPerUnit->times($days, $daily);
        $money = Money::euros($amount);

        return self::row($spec, $days, PayslipUnit::Days, $daily, PayslipUnit::EurosPerUnit, $spec->subtracts ? $money->negated() : $money, new PayslipExplanation(
            self::formula($days, PayslipUnit::Days, $daily, PayslipUnit::EurosPerUnit, $amount).($spec->subtracts ? ', en déduction' : ''),
            \sprintf('Préavis non effectué à la demande de l’employeur, du %s à sa fin le %s : %s jours calendaires dans le mois.', FrenchFormat::date($from), FrenchFormat::date($last), FrenchFormat::number($days)),
            \sprintf('Taux journalier : salaire du contrat%s ÷ jours du mois = %s ÷ %d = %s. %s', self::withStructuralPay($employee), FrenchFormat::amountInEuros($employee->monthlySalary()), $month->days, PayslipUnit::EurosPerUnit->format($daily), $spec->subtracts ? 'Ces jours ne sont pas travaillés : l’indemnité compensatrice de préavis les paie.' : 'L’indemnité compensatrice de préavis paie le salaire que le salarié aurait perçu (article L1234-5 du code du travail) : soumise comme un salaire, elle compte dans le dixième des congés.'),
        ));
    }

    /**
     * The sick pay the employer adds (L1226-1, D1226-1 of the code du travail): the hours whose salary
     * is kept, at the rate of the payslip's absences (absenceRate()) times the item's rate (90 % for the first period, two thirds
     * for the next, four decimals), less the daily allowances of the social security for those days, entered
     * beside the hours - never below zero. Each period is its own rubrique on this base (1220, 1225). The
     * hours are the user's: who has a right to it, from which day and for how long is read on the stop, not here.
     */
    private static function sickPayRow(PayrollItemSpec $spec, PayslipInput $input, BigDecimal $hours): PayslipRow
    {
        $absence = self::absenceRate($input);
        $hourly = $absence['rate'];
        $share = PayrollRateSource::Agreement === $spec->employeeRate->getSource()
            ? self::agreementSickPayShare($spec, $input)
            : (self::percent($spec, $input) ?? throw new \LogicException(\sprintf('Rubrique %s : le maintien de salaire n’a pas de taux.', $spec->code)));
        $rate = $hourly->multipliedBy($share['rate'])->dividedBy(100, 4, RoundingMode::HalfUp);
        $kept = PayslipUnit::EurosPerHour->times($hours, $rate);
        $allowances = $input->variables->amount($spec->code) ?? Money::zero();
        $amount = Money::euros($kept)->minus($allowances);
        $notes = [];
        if ($amount->isNegative()) {
            $notes[] = 'Les indemnités journalières dépassent le salaire maintenu : l’employeur n’ajoute rien.';
            $amount = Money::zero();
        }

        return self::row($spec, $hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, $amount, new PayslipExplanation(
            \sprintf('%s, moins %s d’indemnités journalières = %s', self::formula($hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, $kept), FrenchFormat::amountInEuros($allowances), FrenchFormat::amountInEuros($amount)),
            'Heures d’absence dont le salaire est maintenu, saisies dans les éléments du mois, et indemnités journalières brutes de la sécurité sociale pour ces jours (relevé de la caisse).',
            \sprintf('%s × %s = %s. %s', $absence['origin'], PayslipUnit::Percent->format($share['rate']), PayslipUnit::EurosPerHour->format($rate), $share['origin']),
            $share['source'],
            $notes,
        ));
    }

    /**
     * The rate of a period of the conventional sick pay (step 9A.9a, clause `sick_pay`): the rate the clause gives the
     * period the rubrique names, for the employee's category, in the band of their seniority on the arrest's first day
     * (the payslip's day when the month carries no arrest), as a percent. A rubrique with hours and no such rate cannot
     * be calculated: the refusal says why.
     *
     * @return array{rate: BigDecimal, origin: string, source: ?PayslipSource}
     */
    private static function agreementSickPayShare(PayrollItemSpec $spec, PayslipInput $input): array
    {
        $clause = $input->agreement?->sickPay();
        $period = SickPayClause::periodOfPath($spec->employeeRate->getReferencePath());
        if (null === $input->agreement || null === $clause || null === $period) {
            throw new \LogicException(\sprintf('Rubrique %s : le maintien conventionnel lit la clause « maintien de salaire » de la convention collective du dossier, qui n’en a pas.', $spec->code));
        }
        $employee = $input->employee;
        $day = $input->variables->sickLeaveFrom ?? $input->agreement->day;
        $months = null === $employee->hiredOn ? 0 : AgreementSickPay::seniorityMonths($employee->hiredOn, $day);
        $periods = $clause->periodsFor($input->agreementCategory, $months, $input->variables->sickLeaveNature);
        $rate = $periods[$period - 1]['rate'] ?? throw new \LogicException(\sprintf('Rubrique %s : la convention collective (IDCC %s) n’indemnise pas cette période pour %s au %s (catégorie, ancienneté de %d mois).', $spec->code, $input->agreement->idcc, $employee->name, FrenchFormat::date($day), $months));
        $percent = $rate->multipliedBy(100)->strippedOfTrailingZeros();

        return [
            'rate' => $percent,
            'origin' => \sprintf('Taux de la %s période de la convention collective (IDCC %s) pour %d ans d’ancienneté au %s.', 1 === $period ? 'première' : 'seconde', $input->agreement->idcc, intdiv($months, 12), FrenchFormat::date($day)),
            'source' => PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::SickPay), null),
        ];
    }

    /**
     * The rate of an item counted in hours: the hourly rate of the contract, raised by the premium
     * the item names (regulatory) or by its own percent of it. Overtime and complementary hours (the
     * regulatory premium) are paid on the hourly rate that counts the month's benefits in kind.
     *
     * @return array{rate: BigDecimal, origin: string, source: ?PayslipSource}
     */
    private static function hourlyRate(PayrollItemSpec $spec, PayslipInput $input, Money $inKind): array
    {
        $hourly = $input->employee->hourlyRate();
        $side = $spec->employeeRate;

        return match ($side->getSource()) {
            PayrollRateSource::HourlyRate => ['rate' => $hourly, 'origin' => self::contractRateOrigin($input->employee), 'source' => null],
            PayrollRateSource::HourlyRateWithPremium => (static function () use ($input, $side, $inKind): array {
                $key = (string) $side->getReferenceKey();
                $premium = $input->regulatory->decimal($key, ...$side->pathSegments());
                $by = 'Majoration réglementaire du millésime.';
                // The convention's own band from the 44th hour (1979, step 9D.2): 1110 is its rubrique too.
                $own = 'social.overtime.premium' === $key ? $input->agreement?->overtimeBands()?->rateOf($side->getReferencePath()) : null;
                if (null !== $own) {
                    $key = $input->agreement->key(AgreementClauseType::OvertimeBands);
                    $premium = $own->multipliedBy(100)->strippedOfTrailingZeros();
                    $by = \sprintf('Majoration de la convention collective, IDCC %s.', $input->agreement->idcc);
                }
                [$hourly, $origin] = self::premiumBase($input->employee, $inKind);
                $rate = $hourly->multipliedBy($premium->plus(100))->dividedBy(100, 4, RoundingMode::HalfUp);

                return ['rate' => $rate, 'origin' => \sprintf('%s majoré de %s : %s × (1 + %s) = %s. %s', $origin, PayslipUnit::Percent->format($premium), PayslipUnit::EurosPerHour->format($hourly), PayslipUnit::Percent->format($premium), PayslipUnit::EurosPerHour->format($rate), $by), 'source' => PayslipSource::of($input->regulatory, $key, $side->getReferencePath())];
            })(),
            PayrollRateSource::Fixed => (static function () use ($input, $hourly, $side): array {
                $percent = BigDecimal::of((string) $side->getPercent());
                $rate = $hourly->multipliedBy($percent)->dividedBy(100, 4, RoundingMode::HalfUp);

                return ['rate' => $rate, 'origin' => \sprintf('%s × %s (taux du dossier) = %s.', self::contractRateOrigin($input->employee), PayslipUnit::Percent->format($percent), PayslipUnit::EurosPerHour->format($rate)), 'source' => null];
            })(),
            default => throw new \LogicException(\sprintf('Rubrique %s : « %s » ne donne pas un taux horaire.', $spec->code, $side->getSource()->label())),
        };
    }

    /**
     * The hourly rate an hour of absence comes off at, and the salary kept for an absence is paid at, by the method the
     * payslip names (AbsenceMethod): the contract's hourly rate (salary ÷ monthly hours), or the month's real one
     * (salary ÷ the hours of its working days, PayslipMonth::realHours()), four decimals both. The salary is the pay of the whole
     * month, structural overtime included (step 9D.2).
     *
     * @return array{rate: BigDecimal, origin: string, source: null}
     */
    private static function absenceRate(PayslipInput $input): array
    {
        $employee = $input->employee;
        if (AbsenceMethod::AverageHours === $input->variables->absenceMethod) {
            return ['rate' => $employee->averageRate(), 'origin' => self::averageRateOrigin($employee), 'source' => null];
        }
        $real = PayslipMonth::of($input)->realHours($employee->monthlyHours);
        $rate = $employee->monthlySalary()->toDecimal()->dividedBy($real['hours'], 4, RoundingMode::HalfUp);

        // « Chômé » is said of holidays nobody worked: 1 January worked in an inn is out of the working days all the same (review 9D.R1).
        $off = !array_any($input->variables->publicHolidays, static fn (PublicHolidayEntry $entry): bool => $entry->isWorked());
        $holidays = match ($real['holidays']) {
            0 => '',
            1 => ', hors un jour férié'.($off ? ' chômé' : ''),
            default => \sprintf(', hors %d jours fériés%s', $real['holidays'], $off ? ' chômés' : ''),
        };

        return ['rate' => $rate, 'origin' => \sprintf('Taux horaire réel du mois%s : %s ÷ %s (%d jours ouvrés × %s%s) = %s', self::withStructuralPay($employee), FrenchFormat::amountInEuros($employee->monthlySalary()), PayslipUnit::Hours->format($real['hours']), $real['days'], PayslipUnit::Hours->format($real['daily']), $holidays, PayslipUnit::EurosPerHour->format($rate)), 'source' => null];
    }

    /**
     * The hourly rate the premium of overtime applies to, and where it comes from: the contract's,
     * or, in a month with benefits in kind, (salary + benefits) ÷ monthly hours at four decimals.
     *
     * @return array{0: BigDecimal, 1: string}
     */
    private static function premiumBase(PayslipEmployee $employee, Money $inKind): array
    {
        if ($inKind->isZero()) {
            return [$employee->hourlyRate(), self::contractRateOrigin($employee)];
        }
        $hourly = $employee->baseSalary->plus($inKind)->toDecimal()->dividedBy($employee->baseHours(), 4, RoundingMode::HalfUp);

        return [$hourly, \sprintf('Taux horaire avantages en nature compris : (%s + %s) ÷ %s = %s', FrenchFormat::amountInEuros($employee->baseSalary), FrenchFormat::amountInEuros($inKind), PayslipUnit::Hours->format($employee->baseHours()), PayslipUnit::EurosPerHour->format($hourly))];
    }

    /**
     * A percent: entered in the month, the dossier's own, or a regulatory value. Null when the
     * month gives none for an item whose rate is entered.
     *
     * @return array{rate: BigDecimal, origin: string, source: ?PayslipSource}|null
     */
    private static function percent(PayrollItemSpec $spec, PayslipInput $input): ?array
    {
        $side = $spec->employeeRate;

        switch ($side->getSource()) {
            case PayrollRateSource::Entered:
                $rate = $input->variables->rate($spec->code);

                return null === $rate ? null : ['rate' => $rate, 'origin' => 'Taux saisi dans les éléments du mois : '.PayslipUnit::Percent->format($rate).'.', 'source' => null];
            case PayrollRateSource::Fixed:
                $rate = BigDecimal::of((string) $side->getPercent());

                return ['rate' => $rate, 'origin' => 'Taux du dossier : '.PayslipUnit::Percent->format($rate).'.', 'source' => null];
            case PayrollRateSource::Regulatory:
                $key = (string) $side->getReferenceKey();
                $rate = $input->regulatory->decimal($key, ...$side->pathSegments());

                return ['rate' => $rate, 'origin' => self::regulatoryOrigin($input, $key, $side->getReferencePath(), PayslipUnit::Percent->format($rate)), 'source' => PayslipSource::of($input->regulatory, $key, $side->getReferencePath())];
            default:
                throw new \LogicException(\sprintf('Rubrique %s : « %s » ne donne pas un pourcentage.', $spec->code, $side->getSource()->label()));
        }
    }

    /**
     * The price of one unit counted: a regulatory amount (a meal provided), the dossier's, or a meal's value under the agreement's
     * clause (step 9D.3), null when no clause in force gives one.
     *
     * @return array{rate: BigDecimal, origin: string, source: ?PayslipSource}|null
     */
    private static function unitPrice(PayrollItemSpec $spec, PayslipInput $input): ?array
    {
        $side = $spec->employeeRate;
        if (PayrollRateSource::Amount === $side->getSource() && null !== $side->getAmount()) {
            $price = $side->getAmount()->toDecimal();

            return ['rate' => $price, 'origin' => 'Montant unitaire du dossier : '.PayslipUnit::EurosPerUnit->format($price).'.', 'source' => null];
        }
        if (PayrollRateSource::Regulatory === $side->getSource()) {
            $key = (string) $side->getReferenceKey();
            $price = $input->regulatory->decimal($key, ...$side->pathSegments());

            return ['rate' => $price, 'origin' => self::regulatoryOrigin($input, $key, $side->getReferencePath(), PayslipUnit::EurosPerUnit->format($price)), 'source' => PayslipSource::of($input->regulatory, $key, $side->getReferencePath())];
        }
        if (PayrollRateSource::Agreement === $side->getSource()) {
            $clause = $input->agreement?->mealBenefit();
            $value = $clause?->mealValue($input->regulatory);
            if (null === $input->agreement || null === $clause || null === $value) {
                return null;
            }
            $indemnity = MealBenefitClause::INDEMNITY === $side->getReferencePath();
            $origin = \sprintf('Un repas vaut %s : %s le %s. Convention collective, IDCC %s.', 1 === $clause->multiple ? 'un minimum garanti' : $clause->multiple.' minimums garantis', PayslipUnit::EurosPerUnit->format($value->toDecimal()), FrenchFormat::date($input->regulatory->day), $input->agreement->idcc);

            // The indemnity shows the clause itself, whose contributions are its own rule; the benefit, the day's guaranteed minimum.
            return ['rate' => $value->toDecimal(), 'origin' => $origin.($indemnity ? ' L’indemnité d’un repas non fourni a la même valeur.' : ' La rubrique 4000 le retient au net : il est déjà consommé.'), 'source' => PayslipSource::of($input->regulatory, $indemnity ? $input->agreement->key(AgreementClauseType::MealBenefit) : $clause->valueKey, null)];
        }

        throw new \LogicException(\sprintf('Rubrique %s : « %s » ne donne pas un montant unitaire.', $spec->code, $side->getSource()->label()));
    }

    /** @param list<string> $notes */
    private static function times(PayrollItemSpec $spec, BigDecimal $base, PayslipUnit $baseUnit, string $baseOrigin, BigDecimal $rate, PayslipUnit $rateUnit, string $rateOrigin, ?PayslipSource $source, array $notes = []): PayslipRow
    {
        $amount = $rateUnit->times($base, $rate);
        $money = Money::euros($amount);

        return self::row($spec, $base, $baseUnit, $rate, $rateUnit, $spec->subtracts ? $money->negated() : $money, new PayslipExplanation(
            self::formula($base, $baseUnit, $rate, $rateUnit, $amount).($spec->subtracts ? ', en déduction' : ''),
            $baseOrigin,
            $rateOrigin,
            $source,
            $notes,
        ));
    }

    private static function row(PayrollItemSpec $spec, ?BigDecimal $base, ?PayslipUnit $baseUnit, ?BigDecimal $rate, ?PayslipUnit $rateUnit, Money $amount, PayslipExplanation $explanation): PayslipRow
    {
        return new PayslipRow($spec->code, $spec->label, $spec->kind, $base, $baseUnit, $rate, $rateUnit, $amount, $explanation);
    }

    private static function formula(BigDecimal $base, PayslipUnit $baseUnit, BigDecimal $rate, PayslipUnit $rateUnit, BigDecimal $amount): string
    {
        return \sprintf('%s × %s = %s', $baseUnit->format($base), $rateUnit->format($rate), PayslipUnit::Euros->format($amount));
    }

    private static function contractRateOrigin(PayslipEmployee $employee): string
    {
        return \sprintf('Taux horaire du contrat : %s ÷ %s = %s', FrenchFormat::amountInEuros($employee->baseSalary), PayslipUnit::Hours->format($employee->baseHours()), PayslipUnit::EurosPerHour->format($employee->hourlyRate()));
    }

    private static function averageRateOrigin(PayslipEmployee $employee): string
    {
        return $employee->structuralHours->isZero() && $employee->breakPay->isZero()
            ? self::contractRateOrigin($employee)
            : \sprintf('Taux horaire moyen%s : %s ÷ %s = %s', self::withStructuralPay($employee), FrenchFormat::amountInEuros($employee->monthlySalary()), PayslipUnit::Hours->format($employee->monthlyHours), PayslipUnit::EurosPerHour->format($employee->averageRate()));
    }

    /** What the texts add after « salaire » when the month's pay holds structural overtime, or a paid break. */
    private static function withStructuralPay(PayslipEmployee $employee): string
    {
        return match (true) {
            !$employee->breakPay->isZero() => $employee->structuralPay->isZero() ? ', temps de pause compris' : ', heures structurelles et temps de pause compris',
            default => $employee->structuralPay->isZero() ? '' : ', heures structurelles comprises',
        };
    }

    private static function regulatoryOrigin(PayslipInput $input, string $key, ?string $path, string $value): string
    {
        $read = $input->regulatory->value($key);

        return \sprintf('%s : %s au %s (%s%s).', $read->getLabel(), $value, FrenchFormat::date($input->regulatory->day), $key, null === $path ? '' : ' › '.str_replace('.', ' › ', $path));
    }
}
