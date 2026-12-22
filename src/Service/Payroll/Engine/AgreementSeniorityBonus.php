<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayslipUnit;
use App\Service\Payroll\Agreement\AgreementSeniority;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The conventional seniority bonus read from a payslip's input (AgreementSeniority), and the line of the form
 * `point_multiple` (787, art. 5.1.2, step 9B.3), pure. That line is the twelfth of the year's bonus, prorated on a
 * part-time contract's hours, less:
 *
 * - the hours of the month nobody paid - absences entered in hours, less the hours whose salary is kept (sick pay) -, when
 *   they exceed the days the clause keeps (AgreementSeniority::keepsThrough()): the whole of them, over the hours the
 *   payslip's method values an absence on, so that the bonus is reduced as the salary is;
 * - the days of the month outside the contract, by calendar days as the salary (1230).
 */
final class AgreementSeniorityBonus
{
    /**
     * The bonus of a whole month, null without an agreement carrying the clause, a day of hire, or a level the grid
     * names. The form in points is the same for every level and asks for none; its seniority stops with the contract.
     */
    public static function wholeMonth(PayslipInput $input, Money $company): ?AgreementSeniority
    {
        $employee = $input->employee;
        $clause = $input->agreement?->seniorityBonus();
        if (null === $input->agreement || null === $clause || null === $employee->hiredOn || (null === $input->agreementLevel && !$clause->isPointMultiple())) {
            return null;
        }
        $day = $input->agreement->day;
        if ($clause->isPointMultiple() && null !== $employee->leavesOn && $employee->leavesOn < $day) {
            $day = $employee->leavesOn;
        }

        return AgreementSeniority::of($clause, $input->agreementLevel ?? '', $employee->hiredOn, $day, $employee->monthlyHours, $company, $input->agreement->minimumWage()?->baseValue);
    }

    /** @param list<PayslipRow> $rows the gross rows already made, adjusted by hand */
    public static function pointsRow(PayrollItemSpec $spec, PayslipInput $input, AgreementSeniority $bonus, array $rows): ?PayslipRow
    {
        $clause = $input->agreement?->seniorityBonus();
        $point = $input->agreement?->minimumWage()?->baseValue;
        $employee = $input->employee;
        if (null === $input->agreement || null === $clause || null === $point || null === $bonus->annual || null === $employee->hiredOn) {
            return null;
        }
        $euros = FrenchFormat::amountInEuros(...);
        $formula = \sprintf('%d × %s = %s par an ; ÷ 12 = %s', $bonus->multiple, $euros($point), $euros($bonus->annual), $euros($bonus->fullTime));
        $notes = ['Elle s’ajoute au salaire minimum et à toute prime de l’entreprise.'];
        if ($bonus->prorated) {
            $formula .= \sprintf(' ; × %s ÷ %s = %s', PayslipUnit::Hours->format($employee->monthlyHours), PayslipUnit::Hours->format($clause->referenceHours), $euros($bonus->amount));
            $notes[] = 'Temps partiel : au prorata des heures du contrat.';
        }

        $month = PayslipMonth::of($input);
        $lost = Money::zero();
        $unpaid = self::unpaidHours($input, $rows);
        if ($unpaid->isPositive()) {
            $daily = SickPayMonth::dailyHours($employee->monthlyHours);
            if (AgreementSeniority::keepsThrough($clause->unpaidDaysKept(), $unpaid, $daily, $month->unpaidDays)) {
                $notes[] = \sprintf('%s d’absence non rémunérée, %d jours ouvrables au plus dans le mois : la prime n’est pas réduite.', PayslipUnit::Hours->format($unpaid), $clause->unpaidDaysKept());
            } else {
                $hours = AbsenceMethod::AverageHours === $input->variables->absenceMethod ? $employee->monthlyHours : $month->realHours($employee->monthlyHours)['hours'];
                $lost = AgreementSeniority::reduction($bonus->amount, $unpaid, $hours);
                $formula .= \sprintf(' ; − %s ÷ %s d’absence non rémunérée (%s)', PayslipUnit::Hours->format($unpaid), PayslipUnit::Hours->format($hours), $euros($lost));
                $notes[] = \sprintf('Plus de %d jours ouvrables d’absence non rémunérée dans le mois : la prime est réduite comme le salaire.', $clause->unpaidDaysKept());
            }
        }
        if (!$month->isComplete()) {
            $outside = AgreementSeniority::reduction($bonus->amount, BigDecimal::of($month->outsideDays()), BigDecimal::of($month->days));
            $lost = $lost->plus($outside);
            $formula .= \sprintf(' ; − %d ÷ %d jours hors contrat (%s)', $month->outsideDays(), $month->days, $euros($outside));
        }
        $due = $bonus->due->minus($lost);
        if (!$due->isPositive()) {
            return null;
        }
        if ($lost->isPositive()) {
            $formula .= ' = '.$euros($due);
        }

        return new PayslipRow($spec->code, $spec->label, $spec->kind, null, null, null, null, $due, new PayslipExplanation(
            $formula,
            \sprintf('Ancienneté depuis l’embauche le %s : %d ans ; dernier seuil atteint : %d ans, soit %d fois la valeur de base par an.', FrenchFormat::date($employee->hiredOn), $bonus->years, (int) $bonus->threshold, $bonus->multiple),
            \sprintf('Sans taux : multiple de la valeur de base de la convention collective (IDCC %s) au %s, %s, versé par douzièmes.', $input->agreement->idcc, FrenchFormat::date($input->agreement->day), $euros($point)),
            PayslipSource::of($input->regulatory, $input->agreement->key(AgreementClauseType::SeniorityBonus), null),
            $notes,
        ));
    }

    /**
     * The hours of absence of the month whose salary nobody keeps, as the payslip counts them.
     *
     * @param list<PayslipRow> $rows
     */
    private static function unpaidHours(PayslipInput $input, array $rows): BigDecimal
    {
        $specs = [];
        foreach ($input->plan as $spec) {
            $specs[$spec->code] = $spec;
        }
        $hours = BigDecimal::zero();
        foreach ($rows as $row) {
            $spec = $specs[$row->code] ?? null;
            if (null === $spec || null === $row->base || PayslipUnit::Hours !== $row->baseUnit) {
                continue;
            }
            if (PayslipPresence::isAbsence($spec)) {
                $hours = $hours->plus($row->base);
            } elseif (PayslipPresence::isSickPay($spec)) {
                $hours = $hours->minus($row->base);
            }
        }

        return $hours->isNegative() ? BigDecimal::zero() : $hours;
    }
}
