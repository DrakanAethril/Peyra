<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\RoundingMode;

/**
 * The conventional sick pay capped at the net the employee would have received (step 9A.9b), pure. A clause `sick_pay` of
 * base `gross` (3222, art. 35: « le salarié ne pourra percevoir une somme, quelle qu'en soit la provenance, supérieure à
 * la rémunération nette qu'il aurait perçue s'il avait continué à travailler ») bounds what the month pays: its net to pay
 * before tax plus the daily allowances net of their CSG and CRDS (`social.sick_pay.ijss_levies`, each rounded to the cent)
 * never exceeds the net before tax of the same month without the arrest - the same input with no hours of absence and
 * no sick pay. The excess comes off the conventional rubriques (source `agreement`, base `sick_pay`) in the plan's order,
 * never below zero: the smallest number of cents that is enough, found by halving over engine runs (the net only grows
 * with the gross). The law's rubriques are never cut: the cap is the clause's. A sick pay rubrique forced or added by
 * hand leaves the payslip as the student wrote it.
 */
final class PayslipSickPayCap
{
    public const string LEVIES_KEY = 'social.sick_pay.ijss_levies';

    /** @param \Closure(PayslipInput, ?SickPayCut): Payslip $run the engine, with what it takes off the conventional sick pay */
    public static function apply(PayslipInput $input, Payslip $payslip, \Closure $run): Payslip
    {
        $clause = $input->agreement?->sickPay();
        if (null === $input->agreement || null === $clause || SickPayClause::GROSS !== $clause->base) {
            return $payslip;
        }
        $paid = Money::zero();
        $sickCodes = [];
        foreach ($input->plan as $spec) {
            if (PayslipPresence::isSickPay($spec)) {
                $sickCodes[] = $spec->code;
            }
        }
        foreach ($payslip->rows as $row) {
            if (!\in_array($row->code, $sickCodes, true)) {
                continue;
            }
            if ($row->added || [] !== $row->forced) {
                return $payslip;
            }
            if (self::isConventional($input->plan, $row->code)) {
                $paid = $paid->plus($row->employeeAmount);
            }
        }
        if (!$paid->isPositive()) {
            return $payslip;
        }

        $allowances = Money::sum(array_map(static fn (string $code): Money => $input->variables->amount($code) ?? Money::zero(), $sickCodes));
        ['csg' => $csg, 'crds' => $crds, 'net' => $netAllowances] = self::netAllowances($input, $allowances);
        $reference = $run(self::withoutArrest($input), null)->totals->netBeforeTax;
        $fits = static fn (Payslip $candidate): bool => $candidate->totals->netBeforeTax->plus($netAllowances)->compareTo($reference) <= 0;
        if ($fits($payslip)) {
            return $payslip;
        }

        $low = 1;
        $high = $paid->cents;
        $kept = null;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            $candidate = $run($input, new SickPayCut(Money::cents($middle)));
            if ($fits($candidate)) {
                $high = $middle;
                $kept = $candidate;
            } else {
                $low = $middle + 1;
            }
        }
        $cut = Money::cents($low);
        $net = ($kept ?? $run($input, new SickPayCut($cut)))->totals->netBeforeTax;
        $note = \sprintf(
            'Plafonné au net qu’aurait perçu le salarié (convention collective, IDCC %s) : le net à payer avant impôt du mois sans l’arrêt est de %s ; ce bulletin donne %s, plus %s d’indemnités journalières nettes (%s moins %s de CSG et %s de CRDS) ; %s sont retirés du maintien conventionnel.',
            $input->agreement->idcc,
            FrenchFormat::amountInEuros($reference),
            FrenchFormat::amountInEuros($net),
            FrenchFormat::amountInEuros($netAllowances),
            FrenchFormat::amountInEuros($allowances),
            FrenchFormat::amountInEuros($csg),
            FrenchFormat::amountInEuros($crds),
            FrenchFormat::amountInEuros($cut),
        );

        return $run($input, new SickPayCut($cut, $note));
    }

    /**
     * The daily allowances net of their CSG and CRDS, each levy rounded to the cent.
     *
     * @return array{csg: Money, crds: Money, net: Money}
     */
    public static function netAllowances(PayslipInput $input, Money $allowances): array
    {
        $csg = $allowances->times($input->regulatory->rate(self::LEVIES_KEY, 'csg_rate'), RoundingMode::HalfUp);
        $crds = $allowances->times($input->regulatory->rate(self::LEVIES_KEY, 'crds_rate'), RoundingMode::HalfUp);

        return ['csg' => $csg, 'crds' => $crds, 'net' => $allowances->minus($csg)->minus($crds)];
    }

    /**
     * The gross rows with the cut taken off the conventional sick pay, in the plan's order, none below zero.
     *
     * @param list<PayrollItemSpec> $plan
     * @param list<PayslipRow>      $rows
     *
     * @return list<PayslipRow>
     */
    public static function cut(array $plan, array $rows, ?SickPayCut $cut): array
    {
        if (null === $cut || $cut->amount->isZero()) {
            return $rows;
        }
        $left = $cut->amount;
        $cutRows = [];
        foreach ($rows as $row) {
            if ($left->isPositive() && self::isConventional($plan, $row->code) && $row->employeeAmount->isPositive()) {
                $taken = $row->employeeAmount->compareTo($left) < 0 ? $row->employeeAmount : $left;
                $left = $left->minus($taken);
                $amount = $row->employeeAmount->minus($taken);
                $row = new PayslipRow($row->code, $row->label, $row->kind, $row->base, $row->baseUnit, $row->employeeRate, $row->employeeRateUnit, $amount, new PayslipExplanation(
                    $row->explanation->formula.\sprintf(', moins %s plafonnés au net = %s', FrenchFormat::amountInEuros($taken), FrenchFormat::amountInEuros($amount)),
                    $row->explanation->base,
                    $row->explanation->rate,
                    $row->explanation->source,
                    null === $cut->note ? $row->explanation->notes : [...$row->explanation->notes, $cut->note],
                ), $row->employerRate, $row->employerRateUnit, $row->employerAmount, $row->line, $row->employeeBase, $row->forced, $row->added);
            }
            $cutRows[] = $row;
        }

        return $cutRows;
    }

    /** The month without the arrest: no hours of absence, no sick pay hours nor daily allowances. */
    private static function withoutArrest(PayslipInput $input): PayslipInput
    {
        $quantities = $input->variables->quantities;
        $amounts = $input->variables->amounts;
        foreach ($input->plan as $spec) {
            if (PayslipPresence::isSickPay($spec)) {
                unset($quantities[$spec->code], $amounts[$spec->code]);
            } elseif (PayrollBase::EnteredHours === $spec->base && PayslipPresence::isAbsence($spec)) {
                unset($quantities[$spec->code]);
            }
        }
        $variables = $input->variables;

        return new PayslipInput(
            $input->employee,
            new PayslipVariables($quantities, $amounts, $variables->rates, $variables->paidLeave, $variables->unpaidDays, $variables->compensatoryLeave, $variables->severance, absenceMethod: $variables->absenceMethod),
            $input->regulatory,
            $input->plan,
            $input->establishment,
            $input->yearToDate,
            $input->adjustments,
            $input->agreement,
            $input->agreementLevel,
            $input->agreementCategory,
        );
    }

    /** @param list<PayrollItemSpec> $plan */
    public static function isConventional(array $plan, string $code): bool
    {
        foreach ($plan as $spec) {
            if ($spec->code === $code) {
                return PayrollItemKind::Gross === $spec->kind && PayrollBase::SickPay === $spec->base && PayrollRateSource::Agreement === $spec->employeeRate->getSource()
                    && AgreementClauseType::SickPay->value === $spec->employeeRate->getReferenceKey();
            }
        }

        return false;
    }
}
