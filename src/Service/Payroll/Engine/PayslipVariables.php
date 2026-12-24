<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Enum\Payroll\SickLeaveNature;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The « éléments du mois » of one employee (lot 4, step 4.3), entered on the rubriques of the
 * plan de paie à la manière de Sage, by code: hours or a number on an item that counts them
 * (overtime, an absence, meals), an amount on an item that is one (a bonus, a benefit in kind),
 * a percent on an item whose rate is entered (the seniority bonus) - and the paid leave taken. A
 * sick pay item takes both: the hours its salary is kept for, and the daily allowances of the social
 * security for those days (step 4.3d). The whole calendar days of absence the employer paid nothing for
 * (`unpaidDays`, step 4.3d) take their days off the month's ceiling. The last payslip of a contract
 * (step 4.3e) takes the paid leave acquired and not taken (`compensatoryLeave`: the days left, the hours
 * they stand for, the reference period's gross pay before this month) and, for a dismissal or a
 * conventional termination, what its indemnity is calculated on (`severance`); the end-of-contract
 * indemnity of a fixed-term contract reads the contract's gross pay before this month on its own code.
 * A rubrique with nothing entered does not appear on the payslip. The method of the absences (`absenceMethod`,
 * 2026-12-08) says which hourly rate an hour of absence, of paid leave or of sick leave is valued at; left out, it is
 * the one every payslip used before the choice existed.
 */
final readonly class PayslipVariables
{
    /**
     * @param array<array-key, BigDecimal> $quantities hours or numbers, by code (a code of digits is an int key in PHP)
     * @param array<array-key, Money>      $amounts    by code
     * @param array<array-key, BigDecimal> $rates      percents (« 3 » is 3 %), by code
     */
    public function __construct(
        public array $quantities = [],
        public array $amounts = [],
        public array $rates = [],
        public ?PaidLeave $paidLeave = null,
        public int $unpaidDays = 0,
        public ?PaidLeave $compensatoryLeave = null,
        public ?Severance $severance = null,
        /** The first day of the month's arrest for sickness (step 9A.9a): the conventional sick pay's band is read on it. */
        public ?\DateTimeImmutable $sickLeaveFrom = null,
        public AbsenceMethod $absenceMethod = AbsenceMethod::BEFORE_THE_CHOICE,
        /** What the law pays on the days a guarantee of the net pays: its floor (step 9B.4), null without such a clause or dates. */
        public ?SickPayFloor $legalSickPay = null,
        /** @var array<string, PublicHolidayEntry> what the month's public holidays were, by day « Y-m-d », when not as usual (step 9D.4) */
        public array $publicHolidays = [],
        /** What that arrest comes from (step 9E.6): a work accident has its own seniority. */
        public SickLeaveNature $sickLeaveNature = SickLeaveNature::Illness,
    ) {
        if ($unpaidDays < 0) {
            throw new \InvalidArgumentException('A number of days of absence is not negative.');
        }
        foreach ([$quantities, $rates] as $list) {
            foreach ($list as $value) {
                if ($value->isNegative()) {
                    throw new \InvalidArgumentException('An element of the month is not negative: an absence is an item that subtracts.');
                }
            }
        }
        foreach ($amounts as $amount) {
            if ($amount->isNegative()) {
                throw new \InvalidArgumentException('An element of the month is not negative: an absence is an item that subtracts.');
            }
        }
    }

    public static function none(): self
    {
        return new self();
    }

    public function quantity(string $code): ?BigDecimal
    {
        $value = $this->quantities[$code] ?? null;

        return null === $value || $value->isZero() ? null : $value;
    }

    public function amount(string $code): ?Money
    {
        $value = $this->amounts[$code] ?? null;

        return null === $value || $value->isZero() ? null : $value;
    }

    public function rate(string $code): ?BigDecimal
    {
        $value = $this->rates[$code] ?? null;

        return null === $value || $value->isZero() ? null : $value;
    }
}
