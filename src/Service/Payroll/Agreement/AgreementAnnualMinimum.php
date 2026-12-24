<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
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
 * @phpstan-type AnnualMinimumMonth array{clause: MinimumWageClause, level: string, monthlyHours: BigDecimal, baseSalary: Money, from: \DateTimeImmutable, to: \DateTimeImmutable, presentDays: int, days: int}
 */
final readonly class AgreementAnnualMinimum
{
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
    ) {
    }

    /**
     * Null without a month whose level has an annual minimum.
     *
     * @param list<AnnualMinimumMonth> $months of one calendar year, in order
     */
    public static function of(array $months): ?self
    {
        $minimum = $twelfths = $salary = BigRational::zero();
        $first = $last = null;
        foreach ($months as $month) {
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

        return new self($last['level'], $first['from'], $last['to'], self::cents($minimum), self::cents($salary), self::cents($twelfths));
    }

    public function isMet(): bool
    {
        return $this->baseSalary->compareTo($this->minimum) >= 0 || $this->baseSalary->compareTo($this->twelfths) >= 0;
    }

    private static function cents(BigRational $amount): Money
    {
        return Money::euros($amount->toScale(2, RoundingMode::HalfUp));
    }
}
