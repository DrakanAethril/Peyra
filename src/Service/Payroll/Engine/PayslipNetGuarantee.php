<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayslipUnit;
use App\Service\Payroll\Agreement\LegalSickPayTerms;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The conventional sick pay that guarantees the net (step 9B.4), pure. A clause `sick_pay` of base `net_guarantee` (787,
 * art. 7.3: « l'indemnité nette sera calculée pour compléter, à compter du quatrième jour calendaire d'absence, les
 * indemnités journalières de la sécurité sociale jusqu'à concurrence du salaire net qu'aurait perçu l'intéressé s'il avait
 * travaillé pendant la même période ») says a net, the payslip pays a gross: the conventional rubrique pays the gross
 * whose net to pay before tax is the net before tax of the same month with the guaranteed hours worked, less the daily
 * allowances of those days net of their CSG and CRDS. The days the clause does not guarantee (its waiting days, those
 * the law alone pays) are absent on both sides, so that nothing is made up for them. The gross is found to the cent, by
 * halving over engine runs: the net only grows with the gross, a cent at most for a cent, so the net asked for is
 * reached exactly; zero when the allowances already cover it. The law's rubriques are left as they are, and so is a
 * conventional line forced or added by hand. **The law's complement is a minimum**: when what it pays on the same days
 * (SickPayFloor) is more in euros, the rubrique pays that amount and cites the law; the days stay the agreement's, and
 * each regime counts its own as before.
 *
 * A clause may guarantee a share of the net on some days (2216: 90 %, 65 % or 60 % after the days at 100 %, step 9E.6): those days'
 * net is what the guaranteed hours bring - the net with them worked less the net with them absent -, by hour, and the share not
 * guaranteed comes off the net aimed at. The complement is then parted between the rubriques of the periods by the salary each keeps.
 */
final class PayslipNetGuarantee
{
    /**
     * @param \Closure(PayslipInput, ?SickPayComplement): Payslip                      $run   the engine, with the complement the conventional sick pay pays
     * @param \Closure(PayrollItemSpec): array{hourly: BigDecimal, percent: BigDecimal} $share the hourly rate of an absence and the percent of the net a rubrique's period keeps
     */
    public static function apply(PayslipInput $input, Payslip $payslip, \Closure $run, \Closure $share): Payslip
    {
        if (null === $input->agreement || true !== $input->agreement->sickPay()?->guaranteesNet()) {
            return $payslip;
        }
        $hours = BigDecimal::zero();
        $hourly = null;
        $kept = Money::zero();
        $allowances = Money::zero();
        $partial = [];
        foreach ($payslip->rows as $row) {
            $spec = array_find($input->plan, static fn (PayrollItemSpec $spec): bool => $spec->code === $row->code);
            if (null === $spec || !PayslipSickPayCap::isConventional($input->plan, $row->code)) {
                continue;
            }
            if ($row->added || [] !== $row->forced || null === $row->base || null === $row->employeeRate) {
                return $payslip;
            }
            $hours = $hours->plus($row->base);
            ['hourly' => $hourly, 'percent' => $percent] = $share($spec);
            if ($percent->isLessThan(100)) {
                $partial[] = ['hours' => $row->base, 'percent' => $percent];
            }
            $kept = $kept->plus(Money::euros(PayslipUnit::EurosPerHour->times($row->base, $row->employeeRate)));
            $allowances = $allowances->plus($input->variables->amount($row->code) ?? Money::zero());
        }
        if (null === $hourly || !$kept->isPositive()) {
            return $payslip;
        }

        $reference = $run(self::worked($input, $hours), null)->totals->netBeforeTax;
        ['csg' => $csg, 'crds' => $crds, 'net' => $netAllowances] = PayslipSickPayCap::netAllowances($input, $allowances);
        [$short, $shares] = self::notGuaranteed($partial, $hours, $reference, $run, $input);
        $target = $reference->minus($short)->minus($netAllowances);
        $reaches = static fn (int $cents): bool => $run($input, new SickPayComplement(Money::cents($cents)))->totals->netBeforeTax->compareTo($target) >= 0;
        $high = 0;
        if (!$reaches(0)) {
            // The salary of those hours reaches it, but for the rounding of the lines or a share of the net: twice as much is tried next.
            $low = 0;
            $high = $kept->cents;
            while (!$reaches($high)) {
                $low = $high;
                $high *= 2;
            }
            while ($high - $low > 1) {
                $middle = intdiv($low + $high, 2);
                if ($reaches($middle)) {
                    $high = $middle;
                } else {
                    $low = $middle;
                }
            }
        }

        $euros = FrenchFormat::amountInEuros(...);
        $complement = Money::cents($high);
        $guaranteed = $reference->minus($short);
        $formula = $complement->isZero()
            ? \sprintf('Net garanti %s − indemnités journalières nettes %s = %s, déjà atteint sans complément', $euros($guaranteed), $euros($netAllowances), $euros($target))
            : \sprintf('Net garanti %s − indemnités journalières nettes %s = net à payer avant impôt %s ; le complément brut qui le donne est %s', $euros($guaranteed), $euros($netAllowances), $euros($target), $euros($complement));
        $note = \sprintf(
            'Garantie du net (convention collective, IDCC %s) : le net garanti est le net à payer avant impôt de ce mois si les %s indemnisées avaient été travaillées ; indemnités journalières nettes : %s moins %s de CSG et %s de CRDS. Le brut est cherché au centime : un complément supporte les cotisations, une indemnité journalière la CSG et la CRDS seulement.',
            $input->agreement->idcc,
            PayslipUnit::Hours->format($hours),
            $euros($allowances),
            $euros($csg),
            $euros($crds),
        );
        if ('' !== $shares) {
            $note .= ' '.$shares;
        }

        $floor = $input->variables->legalSickPay?->pays($hourly, $hours, $allowances);
        if (null === $floor) {
            return $run($input, new SickPayComplement($complement, $formula, [$note]));
        }
        if ($floor['amount']->compareTo($complement) <= 0) {
            return $run($input, new SickPayComplement($complement, $formula, [$note, \sprintf('Retenu : la garantie du net, %s ; le maintien légal des mêmes jours donnerait %s.', $euros($complement), $euros($floor['amount']))]));
        }

        return $run($input, new SickPayComplement(
            $floor['amount'],
            \sprintf('Maintien légal des mêmes jours : %s = %s ; plus que la garantie du net (%s)', $floor['formula'], $euros($floor['amount']), $euros($complement)),
            [$note, \sprintf('Retenu : le maintien légal, %s, plus élevé que la garantie du net (%s) ; la loi est un minimum.', $euros($floor['amount']), $euros($complement))],
            PayslipSource::of($input->regulatory, LegalSickPayTerms::RATES_KEY, null),
        ));
    }

    /**
     * What the guaranteed days leave out of the net aimed at, when some keep a share of it alone: for each of their periods, the
     * net those hours bring - all of them worked against all of them absent - by hour, times the percent not kept.
     *
     * @param list<array{hours: BigDecimal, percent: BigDecimal}>  $partial
     * @param \Closure(PayslipInput, ?SickPayComplement): Payslip $run
     *
     * @return array{Money, string} and the sentence that says it, empty when the whole net is kept
     */
    private static function notGuaranteed(array $partial, BigDecimal $hours, Money $reference, \Closure $run, PayslipInput $input): array
    {
        if ([] === $partial || $hours->isZero()) {
            return [Money::zero(), ''];
        }
        $brought = $reference->minus($run($input, new SickPayComplement(Money::zero()))->totals->netBeforeTax);
        $short = Money::zero();
        $shares = [];
        foreach ($partial as $period) {
            $lost = $brought->times($period['hours']->multipliedBy(BigDecimal::of(100)->minus($period['percent']))->dividedBy($hours->multipliedBy(100), 12, RoundingMode::HalfUp), RoundingMode::HalfUp);
            $short = $short->plus($lost);
            $shares[] = \sprintf('%s à %s du net : %s en moins', PayslipUnit::Hours->format($period['hours']), PayslipUnit::Percent->format($period['percent']), FrenchFormat::amountInEuros($lost));
        }

        return [$short, \sprintf('Ces %s apportent un net de %s ; la convention n’en garantit qu’une part sur certaines : %s.', PayslipUnit::Hours->format($hours), FrenchFormat::amountInEuros($brought), implode(' ; ', $shares))];
    }

    /**
     * Which of the guarantee and the law the payslip pays, as its line says it; null when nothing was compared.
     *
     * @param list<PayrollItemSpec> $plan
     */
    public static function verdict(Payslip $payslip, array $plan): ?string
    {
        foreach ($payslip->rows as $row) {
            if (PayslipSickPayCap::isConventional($plan, $row->code)) {
                return $row->explanation->notes[1] ?? null;
            }
        }

        return null;
    }

    /**
     * The gross rows with the complement on the conventional sick pay, parted between the rubriques of two periods by the
     * salary each keeps, the last one taking what is left.
     *
     * @param list<PayrollItemSpec> $plan
     * @param list<PayslipRow>      $rows
     *
     * @return list<PayslipRow>
     */
    public static function complemented(array $plan, array $rows, ?SickPayComplement $complement): array
    {
        if (null === $complement) {
            return $rows;
        }

        $kept = [];
        foreach ($rows as $index => $row) {
            if (PayslipSickPayCap::isConventional($plan, $row->code)) {
                $kept[$index] = null === $row->base || null === $row->employeeRate ? BigDecimal::zero() : $row->base->multipliedBy($row->employeeRate);
            }
        }
        $total = array_reduce($kept, static fn (BigDecimal $sum, BigDecimal $one): BigDecimal => $sum->plus($one), BigDecimal::zero());
        $left = $complement->amount;
        foreach ($kept as $index => $salary) {
            $row = $rows[$index];
            $part = $index === array_key_last($kept) || $total->isZero() ? $left : $complement->amount->times($salary->dividedBy($total, 12, RoundingMode::HalfUp), RoundingMode::HalfUp);
            $left = $left->minus($part);
            $formula = $complement->formula ?? $row->explanation->formula;
            $rows[$index] = new PayslipRow($row->code, $row->label, $row->kind, $row->base, $row->baseUnit, $row->employeeRate, $row->employeeRateUnit, $part, new PayslipExplanation(
                1 === \count($kept) ? $formula : \sprintf('%s ; part de cette période, au prorata du salaire maintenu : %s', $formula, FrenchFormat::amountInEuros($part)),
                $row->explanation->base,
                $row->explanation->rate,
                $complement->source ?? $row->explanation->source,
                $complement->notes,
            ), $row->employerRate, $row->employerRateUnit, $row->employerAmount, $row->line, $row->employeeBase, $row->forced, $row->added);
        }

        return array_values($rows);
    }

    /** The month with the guaranteed hours worked: taken off the hours of absence, and no conventional sick pay. */
    private static function worked(PayslipInput $input, BigDecimal $guaranteed): PayslipInput
    {
        $variables = $input->variables;
        $quantities = $variables->quantities;
        $amounts = $variables->amounts;
        foreach (array_reverse($input->plan) as $spec) {
            if (PayslipSickPayCap::isConventional($input->plan, $spec->code)) {
                unset($quantities[$spec->code], $amounts[$spec->code]);
            } elseif (PayrollBase::EnteredHours === $spec->base && PayslipPresence::isAbsence($spec) && isset($quantities[$spec->code])) {
                $taken = BigDecimal::min($quantities[$spec->code], $guaranteed);
                $quantities[$spec->code] = $quantities[$spec->code]->minus($taken);
                $guaranteed = $guaranteed->minus($taken);
            }
        }

        return new PayslipInput(
            $input->employee,
            new PayslipVariables($quantities, $amounts, $variables->rates, $variables->paidLeave, $variables->unpaidDays, $variables->compensatoryLeave, $variables->severance, $variables->sickLeaveFrom, $variables->absenceMethod, null, $variables->publicHolidays, $variables->sickLeaveNature),
            $input->regulatory,
            $input->plan,
            $input->establishment,
            $input->yearToDate,
            $input->adjustments,
            $input->agreement,
            $input->agreementLevel,
            $input->agreementCategory,
            $input->workingTimeModality,
            $input->annualBonus,
        );
    }
}
