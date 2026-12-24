<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollItemKind;
use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Engine\PayslipPresence;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The year's check of an annual conventional minimum (`annual_points`, 787, art. 5.1.1.1: real salaries are compared with
 * the annual minima « pour douze mois de travail »), on the last payslip of the calendar year or of the contract: the base
 * salary of the months present against their share of the annual minimum - each month a twelfth of the annual minimum in
 * force on its pay day, on the hours of the contract, by calendar days in a month begun or left on the way. The base salary
 * is the contract's: an absence lowers neither side. Pure.
 *
 * Each payslip has been checked against the twelfth rounded to the cent, which may be some cents a year under the text's
 * amount: a year whose every month met its twelfth is met.
 *
 * The forfait in days of 2216 (avenants n° 95 and 99, art. 3, step 9E.5) is checked the same way, on the days of the contract and the
 * months spent in the level; its minimum counts « l'ensemble des éléments de salaire », so the other gross pay of those months is added
 * to the base salary (otherPayOf()).
 *
 * @phpstan-type AnnualMinimumMonth array{clause: MinimumWageClause, level: string, monthlyHours: BigDecimal, baseSalary: Money, from: \DateTimeImmutable, to: \DateTimeImmutable, presentDays: int, days: int, forfait?: array{days: int, months: int}|null}
 */
final readonly class AgreementAnnualMinimum
{
    private const array OTHER_PAY = [PayrollBase::BaseSalary, PayrollBase::EnteredHours, PayrollBase::EnteredCount, PayrollBase::EnteredAmount, PayrollBase::AgreementSeniority, PayrollBase::HolidayBonus, PayrollBase::AnnualBonus, PayrollBase::PublicHolidayDays];

    private function __construct(
        /** The level of the last month. */
        public string $level,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        /** The minimum of the period, exact then rounded once to the cent. */
        public Money $minimum,
        /** The base salary of the period. */
        public Money $baseSalary,
        /** The twelfths to the cent, what the payslips were checked against. */
        private Money $twelfths,
        /** The days a year of the forfait of the last month; null: a contract in hours. */
        public ?int $forfaitDays = null,
        /** What the payslips paid besides the base salary, counted for a forfait; null: not read. */
        public ?Money $otherPay = null,
    ) {
    }

    /**
     * Null without a month whose level has an annual minimum.
     *
     * @param list<AnnualMinimumMonth> $months of one calendar year, in order
     */
    public static function of(array $months, ?Money $otherPay = null): ?self
    {
        $minimum = $twelfths = $salary = BigRational::zero();
        $first = $last = null;
        foreach ($months as $month) {
            $forfait = $month['forfait'] ?? null;
            if (null !== $forfait) {
                $annual = $month['clause']->forfaitFor($month['level'], $forfait['months'], $forfait['days']);
                if (null === $annual) {
                    continue;
                }
                $present = BigRational::ofFraction($month['presentDays'], $month['days']);
                $minimum = $minimum->plus($present->multipliedBy($annual)->dividedBy(12));
                $twelfths = $twelfths->plus($present->multipliedBy($annual->dividedBy(12)->toScale(2, RoundingMode::HalfUp)));
                $salary = $salary->plus($present->multipliedBy($month['baseSalary']->toDecimal()));
                $first ??= $month;
                $last = $month;
                continue;
            }
            $annual = $month['clause']->annualFor($month['level']);
            $monthly = $month['clause']->amountFor($month['level']);
            if (null === $annual || null === $monthly) {
                continue;
            }
            $present = BigRational::ofFraction($month['presentDays'], $month['days']);
            $minimum = $minimum->plus($present->multipliedBy($annual->toDecimal())->multipliedBy($month['monthlyHours'])->dividedBy($month['clause']->monthlyReferenceHours())->dividedBy(12));
            $twelfths = $twelfths->plus($present->multipliedBy(AgreementMinimum::prorated($month['clause'], $monthly, $month['monthlyHours'])->toDecimal()));
            $salary = $salary->plus($present->multipliedBy($month['baseSalary']->toDecimal()));
            $first ??= $month;
            $last = $month;
        }
        if (null === $first || null === $last) {
            return null;
        }

        return new self($last['level'], $first['from'], $last['to'], self::cents($minimum), self::cents($salary), self::cents($twelfths), $last['forfait']['days'] ?? null, null === ($last['forfait'] ?? null) ? null : $otherPay);
    }

    public function isMet(): bool
    {
        return $this->pay()->compareTo($this->minimum) >= 0 || $this->pay()->compareTo($this->twelfths) >= 0;
    }

    /** What is compared with the minimum. */
    public function pay(): Money
    {
        return $this->baseSalary->plus($this->otherPay ?? Money::zero());
    }

    /**
     * The gross pay of a payslip besides the salary, whole or in part: the bonuses, the benefits in kind - neither an absence nor what
     * makes up for it, nor the paid leave, nor what the end of the contract pays.
     *
     * @param list<PayslipRow>      $rows
     * @param list<PayrollItemSpec> $plan
     */
    public static function otherPayOf(array $rows, array $plan): Money
    {
        $codes = [];
        foreach ($plan as $spec) {
            if (PayrollItemKind::Gross === $spec->kind && !PayslipPresence::isAbsence($spec) && \in_array($spec->base, self::OTHER_PAY, true)) {
                $codes[] = $spec->code;
            }
        }

        return Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, array_filter($rows, static fn (PayslipRow $row): bool => \in_array($row->code, $codes, true))));
    }

    private static function cents(BigRational $amount): Money
    {
        return Money::euros($amount->toScale(2, RoundingMode::HalfUp));
    }
}
