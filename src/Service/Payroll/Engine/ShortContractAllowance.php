<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;

/**
 * The allowance on the withholding tax's base of a short fixed-term contract (step 14.1), pure: when the tax office sent no rate,
 * half the net taxable minimum wage comes off the net taxable before the neutral rate's grid is read, and the rate applies to what is
 * left (CGI art. 204 H, III, 1, d; BOI-IR-PAS-20-20-30-10, § 230 to 290). The amount is a dated value (BOI-BAREME-000037, IV), in
 * force on the payslip's day.
 *
 * - **Which contracts**: a fixed-term one whose initial term is within two months, counted from date to date (15 January to 14 March,
 *   not to the 15th). A contract renewed, or with no precise term, names its first term, or its minimum period
 *   (Employee::$contractInitialTerm), else its end is its initial term. How it ends does not matter.
 * - **Which months**: those the first two months of the contract cover - three calendar months when it starts during one -, but not a
 *   month the contract goes on in beyond its first two months (§ 290, example 2), nor one that starts after them, paid to somebody whose
 *   term has passed and who has not left.
 */
final class ShortContractAllowance
{
    public const string KEY = 'social.withholding_tax.short_contract_allowance';

    /** The last day of the two months that start on the day of hire: the eve of the same date, or the month's last day when it has no such date. */
    public static function twoMonthsEnd(\DateTimeImmutable $hiredOn): \DateTimeImmutable
    {
        $month = $hiredOn->setTime(0, 0)->modify('first day of +2 months');
        $day = (int) $hiredOn->format('j');

        return $day > (int) $month->format('t') ? $month->modify('last day of this month') : $month->modify(\sprintf('%+d days', $day - 2));
    }

    /** The term that counts, or null when the contract is not a short one. */
    public static function shortTerm(PayslipEmployee $employee): ?\DateTimeImmutable
    {
        $term = ($employee->contractInitialTerm ?? $employee->contractEndsOn)?->setTime(0, 0);

        return ContractType::FixedTerm === $employee->contractType && null !== $employee->hiredOn && null !== $term && $term <= self::twoMonthsEnd($employee->hiredOn) ? $term : null;
    }

    /** Whether the month of that day is one the allowance covers; the rate sent, which leaves it out, is the caller's to read. */
    public static function covers(PayslipEmployee $employee, \DateTimeImmutable $day): bool
    {
        if (null === $employee->hiredOn || null === self::shortTerm($employee)) {
            return false;
        }
        $twoMonths = self::twoMonthsEnd($employee->hiredOn);
        $last = $day->setTime(0, 0)->modify('last day of this month');
        $end = $employee->leavesOn ?? $employee->contractEndsOn;

        return $day->setTime(0, 0)->modify('first day of this month') <= $twoMonths && (null === $end ? $last : min($last, $end->setTime(0, 0))) <= $twoMonths;
    }

    /** What comes off that net taxable, which it never takes below nought; null when the values read do not know the rule. */
    public static function on(RegulatorySnapshot $regulatory, Money $netTaxable): ?Money
    {
        if (!$regulatory->has(self::KEY)) {
            return null;
        }
        $allowance = $regulatory->money(self::KEY);

        return $netTaxable->compareTo($allowance) < 0 ? $netTaxable : $allowance;
    }
}
