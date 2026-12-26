<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing\Neodes;

use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\FiledHours;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollCeiling;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayslipLine;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipPresence;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Filing\FiledExit;
use App\Service\Payroll\Filing\FiledItem;
use App\Service\Payroll\Filing\FiledMonthPay;
use App\Service\Payroll\Filing\FiledPay;
use App\Service\Payroll\Filing\FiledPerson;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What one validated payslip declares (lot 13, § 4.1): the payment and its withholding tax, the pay by type, the hours,
 * the sums of the end of a contract, the net social amount and the bases. Every amount is a figure of the payslip or the
 * sum of its lines; nothing is calculated again.
 *
 * The gross pay (type 001) is the pay unemployment benefits stand on (002) plus the sums declared apart in blocks 52: the
 * norm keeps them out of it, the notice paid and not worked included.
 *
 * Structural overtime (step 9D.2; net-entreprises, fiche 3350) is part of the base salary (010) and has a type of its own (018), in a
 * month with an absence for what is held to be done of it, as the payslip counts it (PayslipPresence::prorated()).
 *
 * The meals an agreement owes and the employer provides (step 9D.3) are part of the gross pay, and declared again on their own
 * (block 54, type 02); the indemnity of a meal not provided is gross pay like any other.
 */
final class NeodesPay
{
    /** What each base of the plan de paie is declared as in a block 52; the taxable part of a severance follows its exempt part. */
    private const array SUMS = [
        PayrollBase::ConventionalBreak->value => '001',
        PayrollBase::MandatoryRetirement->value => '003',
        PayrollBase::RetirementDeparture->value => '005',
        PayrollBase::Dismissal->value => '007',
        PayrollBase::FixedTermEnd->value => '011',
        PayrollBase::EarlyTerminationDamages->value => '017',
        PayrollBase::LeaveCompensation->value => '020',
        PayrollBase::NoticePay->value => '023',
    ];
    private const array SUM_NAMES = [
        '001' => 'Indemnité de rupture conventionnelle',
        '003' => 'Indemnité de mise à la retraite',
        '005' => 'Indemnité de départ à la retraite',
        '007' => 'Indemnité de licenciement',
        '011' => 'Indemnité de fin de CDD',
        '017' => 'Dommages et intérêts de rupture d’un CDD',
        '020' => 'Indemnité compensatrice de congés payés',
        '023' => 'Indemnité compensatrice de préavis non effectué',
    ];

    /**
     * @param array<string, FiledItem> $items     what the rubriques stand on, by « r » and code
     * @param ?string                  $attaching « 01 » the last month of an end of contract, « 02 » the one before; null in the DSN of a month
     */
    public static function write(NeodesWriter $writer, FiledPerson $person, FiledPay $filed, array $items, \DateTimeImmutable $month, ?FiledExit $exit, ?string $attaching): void
    {
        $contract = $person->contract;
        $number = NeodesEmployee::contractNumber($person);
        $payslip = $filed->payslip();
        $payDay = $month->modify('last day of this month');
        $pay = FiledMonthPay::of($month, $contract->hiredOn, $exit->on ?? $payDay, $payslip, $items, $filed->sickLeave, $filed->unpaidDays);
        $monthly = null === $attaching;

        $writer->open('S21.G00.50');
        $writer->date('001', $payDay);
        if ($monthly) {
            self::tax($writer, $payslip);
        } else {
            $writer->put('020', $attaching, '01' === $attaching ? 'Dernier mois du contrat' : 'Mois précédent');
        }

        [$sums, $apart] = self::sums($payslip, $items, $exit);
        $salary = $payslip->gross->minus($apart);
        $block = static function (string $type, string $name, Money $amount, ?BigDecimal $hours = null) use ($writer, $pay, $number): void {
            $writer->open('S21.G00.51');
            $writer->date('001', $pay->from);
            $writer->date('002', $pay->to);
            $writer->put('010', $number);
            $writer->put('011', $type, $name);
            if (null !== $hours) {
                $writer->quantity('012', $hours, '%s heures');
            }
            $writer->amount('013', $amount);
        };
        $block('001', 'Rémunération brute non plafonnée', $payslip->gross);
        $block('002', 'Salaire brut pour l’assurance chômage', $salary);
        $timed = array_any($items, static fn (FiledItem $item): bool => null !== $item->hours);
        if (!$timed) {
            // A filing made before the hours were frozen (step 13.4): nothing says them, « 0 » would be false.
            $writer->omit('Les heures payées et le salaire rétabli : ce dépôt date d’avant que Peyra garde les heures', ['S21.G00.53', 'S21.G00.51, type 003']);
        } elseif (!NeodesEmployee::countsDays($contract)) {
            $writer->open('S21.G00.53');
            $writer->put('001', '01', 'Travail rémunéré');
            $writer->quantity('002', $pay->hours(), '%s heures');
            if (BigDecimal::of($pay->absenceHours)->isPositive()) {
                $writer->open('S21.G00.53');
                $writer->put('001', '02', 'Absence non payée, ou payée en partie');
                $writer->quantity('002', $pay->absenceHours, '%s heures');
            }
        }
        if ($monthly && $timed) {
            if (BigDecimal::of($pay->absenceHours)->isZero()) {
                $block('003', 'Salaire rétabli (sans absence, le même)', $salary);
            } else {
                $writer->omit('Le salaire rétabli, c’est-à-dire le salaire du mois sans l’absence : le bulletin ne le donne pas', ['S21.G00.51, type 003'], $person->name());
            }
        }
        $block('010', 'Salaire de base', self::baseSalary($payslip, $items) ?? $contract->baseSalary);
        $hours = static fn (string $code): ?FiledHours => ($items['r'.$code] ?? null)?->hours;
        $ratio = PayslipPresence::ratioOf($payslip->rows, static fn (string $code): bool => $hours($code)?->isSalary() ?? false, static fn (string $code): bool => \in_array($hours($code), [FiledHours::Absence, FiledHours::Outside], true) || PayrollBase::SickPay === ($items['r'.$code] ?? null)?->base);
        foreach ($payslip->rows as $row) {
            if (FiledHours::Structural === $hours($row->code) && null !== $row->base) {
                $block('018', 'Heures supplémentaires structurelles', Money::euros(PayslipPresence::prorated($row->employeeAmount->toDecimal(), $ratio)), PayslipPresence::prorated($row->base, $ratio));
            }
        }
        foreach ($payslip->rows as $row) {
            if (FiledHours::Overtime === ($items['r'.$row->code] ?? null)?->hours && null !== $row->base && $row->employeeAmount->isPositive()) {
                $block('017', 'Heures supplémentaires ou complémentaires', $row->employeeAmount, $row->base);
            }
        }
        foreach ($sums as $type => $amount) {
            $writer->open('S21.G00.52');
            $writer->put('001', $type, self::SUM_NAMES[$type]);
            $writer->amount('002', $amount);
            $writer->put('006', $number);
        }
        $meals = Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, array_values(array_filter($payslip->rows, static fn (PayslipRow $row): bool => ($items['r'.$row->code] ?? null)?->isMealProvided() ?? false))));
        if ($meals->isPositive()) {
            $writer->open('S21.G00.54');
            $writer->put('001', '02', 'Avantage en nature : repas');
            $writer->amount('002', $meals);
            $writer->date('003', $pay->from);
            $writer->date('004', $pay->to);
            $writer->put('005', $number);
        }
        if ($monthly) {
            foreach (['01' => ['Heures supplémentaires exonérées d’impôt', $payslip->totals->exemptOvertime], '03' => ['Montant net social', $payslip->totals->netSocial]] as $type => [$name, $amount]) {
                if ('03' === $type || $amount->isPositive()) {
                    $writer->open('S21.G00.58');
                    $writer->date('001', $month);
                    $writer->date('002', $payDay);
                    $writer->put('003', $type, $name);
                    $writer->amount('004', $amount);
                }
            }
        }
        $bases = self::bases($payslip, $items);
        if ([] === $bases && $payslip->gross->isZero()) {
            $writer->omit('Les assiettes d’un mois sans salaire : elles sont à zéro, et le bulletin n’imprime aucune cotisation', ['S21.G00.78'], $person->name());
        }
        foreach ($bases as $code => [$name, $base]) {
            $writer->open('S21.G00.78');
            $writer->put('001', $code, $name);
            $writer->date('002', $pay->from);
            $writer->date('003', $pay->to);
            $writer->put('004', (string) $base, FrenchFormat::quantity($base).' €');
        }
    }

    private static function tax(NeodesWriter $writer, Payslip $payslip): void
    {
        $totals = $payslip->totals;
        $writer->amount('002', $totals->netTaxable);
        $paid = self::paid($payslip);
        $writer->put('004', (string) $paid->toDecimal()->toScale(2), FrenchFormat::amountInEuros($paid).($totals->netTaxable->isZero() ? ', le brut moins les cotisations salariales' : ', le net fiscal moins la CSG et la CRDS non déductibles et la part patronale de santé').'. Ce n’est pas le net à payer du bulletin');
        $writer->quantity('006', $totals->withholdingRate, '%s %%');
        $writer->put('007', $totals->neutralRate ? '13' : '01', $totals->neutralRate ? 'Barème du taux neutre' : 'Taux envoyé par les impôts');
        if (!$totals->withholdingTax->isNegative()) {
            $writer->amount('009', $totals->withholdingTax);
        }
        if (null !== $totals->apprenticeExempt && $totals->apprenticeExempt->isPositive()) {
            $writer->amount('011', $totals->apprenticeExempt);
        }
        if (!$totals->netTaxable->isNegative()) {
            // Less a short contract's allowance, which stays in the net taxable (002), as the cahier technique says of it; the base
            // typed on the payslip where one was.
            $writer->amount('013', $payslip->withholdingBase());
        }
    }

    /**
     * « Montant net versé » as the norm defines it (P26V01, S21.G00.50.004), which is not the payslip's net to pay: the net
     * taxable, less the CSG and CRDS that are not deductible and the employer's share of the complementary health; for a pay
     * that is not taxable at all - an apprentice's -, the gross pay less the employee contributions.
     */
    private static function paid(Payslip $payslip): Money
    {
        $totals = $payslip->totals;
        if ($totals->netTaxable->isZero()) {
            return $payslip->gross->minus($totals->employeeContributions);
        }
        $paid = $totals->netTaxable;
        foreach ($payslip->rows as $row) {
            $paid = $paid->minus(match ($row->line) {
                PayslipLine::CsgCrdsNonDeductible => $row->employeeAmount,
                PayslipLine::ComplementaryHealth => $row->employerAmount ?? Money::zero(),
                default => Money::zero(),
            });
        }

        return $paid;
    }

    /**
     * The sums declared in blocks 52, by type, each once - the norm takes no type twice -, then what they take from the gross pay.
     *
     * @param array<string, FiledItem> $items
     *
     * @return array{array<string, Money>, Money}
     */
    private static function sums(Payslip $payslip, array $items, ?FiledExit $exit): array
    {
        $sums = [];
        $apart = Money::zero();
        $severance = null;
        $subject = Money::zero();
        foreach ($payslip->rows as $row) {
            $base = ($items['r'.$row->code] ?? null)?->base;
            if (null === $base || !$row->employeeAmount->isPositive() || !\in_array($row->kind, [PayrollItemKind::Gross, PayrollItemKind::NotSubject], true)) {
                continue;
            }
            $type = self::SUMS[$base->value] ?? null;
            if (PayrollBase::SeveranceSubject === $base) {
                $subject = $subject->plus($row->employeeAmount);
            } elseif (null !== $type) {
                $sums[$type] = ($sums[$type] ?? Money::zero())->plus($row->employeeAmount);
                $severance = $base->isSeveranceExempt() ? $type : $severance;
            } else {
                continue;
            }
            if (PayrollItemKind::Gross === $row->kind) {
                $apart = $apart->plus($row->employeeAmount);
            }
        }
        if ($subject->isPositive()) {
            $type = $severance ?? match ($exit?->reason) {
                ExitReason::ConventionalTermination => '001',
                ExitReason::MandatoryRetirement => '003',
                default => '007',
            };
            $sums[$type] = ($sums[$type] ?? Money::zero())->plus($subject);
        }
        ksort($sums, \SORT_STRING);

        return [$sums, $apart];
    }

    /** @param array<string, FiledItem> $items */
    private static function baseSalary(Payslip $payslip, array $items): ?Money
    {
        $salary = array_filter($payslip->rows, static fn (PayslipRow $row): bool => ($items['r'.$row->code] ?? null)?->hours?->isSalary() ?? false);

        return [] === $salary ? null : Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, array_values($salary)));
    }

    /**
     * The bases the payslip prints, each read on the first contribution that stands on it. The capped one goes with the
     * uncapped one, or neither is written.
     *
     * @param array<string, FiledItem> $items
     *
     * @return array<string, array{string, BigDecimal}>
     */
    private static function bases(Payslip $payslip, array $items): array
    {
        $names = ['02' => 'Assiette plafonnée', '03' => 'Assiette déplafonnée', '04' => 'Assiette de la CSG', '07' => 'Assiette de l’assurance chômage'];
        $bases = [];
        foreach ($payslip->rows as $row) {
            $item = $items['r'.$row->code] ?? null;
            $code = match (true) {
                null === $item || null === $row->base || PayrollItemKind::Contribution !== $row->kind => null,
                PayrollBase::CsgBase === $item->base => '04',
                PayrollBase::Gross !== $item->base => null,
                PayrollCeiling::Tranche1 === $item->ceiling => '02',
                PayrollCeiling::None === $item->ceiling => '03',
                PayrollCeiling::FourCeilings === $item->ceiling => '07',
                default => null,
            };
            if (null !== $code && null !== $row->base) {
                $bases[$code] ??= [$names[$code], $row->base->toScale(2, RoundingMode::HalfUp)];
            }
        }
        if (isset($bases['02']) !== isset($bases['03'])) {
            unset($bases['02'], $bases['03']);
        }
        ksort($bases, \SORT_STRING);

        return $bases;
    }
}
