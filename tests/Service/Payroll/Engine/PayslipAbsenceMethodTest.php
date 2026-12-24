<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Enum\Payroll\PayslipUnit;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The method of the absences (2026-12-08, AbsenceMethod): on the month's real hours, an hour of absence, of paid
 * leave or of sick leave comes off - and its salary kept is paid - at the salary over the hours of the month's
 * working days (Monday to Friday less the public holidays, 7,00 h a day for 151,67 h); on the monthly hours, at the contract's hourly rate, as
 * every payslip made before. Every expected figure is worked out by hand in the comments, never copied from the engine.
 */
final class PayslipAbsenceMethodTest extends TestCase
{
    use StandardPlanFixture;

    public function testTheRealHoursOfAMonth(): void
    {
        // February 2026 starts on a Sunday: four whole weeks, 20 working days; March 2026, 22; a part time of 104 h
        // works 104 × 12 ÷ 52 = 24,00 h a week, 4,80 h a day.
        self::assertSame([20, 0, '7.00', '140.00'], $this->real('2026-02-28', '151.67'));
        self::assertSame([22, 0, '7.00', '154.00'], $this->real('2026-03-31', '151.67'));
        self::assertSame([22, 0, '4.80', '105.60'], $this->real('2026-03-31', '104'));
        // May 2026: 21 days Monday to Friday, less Friday 1st, Friday 8th, Ascension (Thursday 14th) and Whit Monday
        // (25th), taken as days off: 17 days, 119 h. November: 21 less Wednesday 11th; December: 23 less Friday 25th.
        self::assertSame([17, 4, '7.00', '119.00'], $this->real('2026-05-31', '151.67'));
        self::assertSame([20, 1, '7.00', '140.00'], $this->real('2026-11-30', '151.67'));
        self::assertSame([22, 1, '7.00', '154.00'], $this->real('2026-12-31', '151.67'));
    }

    /** Kevin Brun, February 2026, 1 823,03, 7 h of unpaid absence: a short month dearer than the average. */
    public function testAnAbsenceInAShortMonth(): void
    {
        $real = $this->payslip('2026-02-28', '1823.03', new PayslipVariables(quantities: ['1200' => BigDecimal::of('7')], absenceMethod: AbsenceMethod::RealHours));

        // 1 823,03 ÷ 140,00 = 13,021642… → 13,0216 ; 7 h × 13,0216 = 91,1512 → 91,15, taken off.
        $this->assertRow($real, '1200', '7', '13.0216', '-91.15');
        self::assertSame('1731.88', (string) $real->gross->toDecimal());
        self::assertStringContainsString('20 jours ouvrés', $real->row('1200')->explanation->rate ?? '');

        // On the monthly hours: 1 823,03 ÷ 151,67 = 12,0197 ; × 7 h = 84,14, as before the choice.
        $average = $this->payslip('2026-02-28', '1823.03', new PayslipVariables(quantities: ['1200' => BigDecimal::of('7')], absenceMethod: AbsenceMethod::AverageHours));
        $this->assertRow($average, '1200', '7', '12.0197', '-84.14');
    }

    /** The same absence in March 2026 (22 working days): cheaper than the average. */
    public function testAnAbsenceInALongMonth(): void
    {
        $payslip = $this->payslip('2026-03-31', '1823.03', new PayslipVariables(quantities: ['1200' => BigDecimal::of('7')], absenceMethod: AbsenceMethod::RealHours));

        // 1 823,03 ÷ 154,00 = 11,837857… → 11,8379 ; 7 h × 11,8379 = 82,8653 → 82,87.
        $this->assertRow($payslip, '1200', '7', '11.8379', '-82.87');
    }

    /** A payslip whose elements name no method is calculated on the monthly hours: no earlier payslip moves. */
    public function testNoMethodNamedIsTheMonthlyHours(): void
    {
        $payslip = $this->payslip('2026-02-28', '1823.03', new PayslipVariables(quantities: ['1200' => BigDecimal::of('7')]));

        $this->assertRow($payslip, '1200', '7', '12.0197', '-84.14');
    }

    /** August 2026 (21 working days, 147 h), 2 600,00, 12 days of paid leave (70 h): the salary kept gives back what was taken. */
    public function testPaidLeaveKeptAtTheRealRate(): void
    {
        $payslip = $this->payslip('2026-08-31', '2600.00', new PayslipVariables(paidLeave: new PaidLeave('70', '12', '30', Money::euros('29000.00')), absenceMethod: AbsenceMethod::RealHours));

        // 2 600,00 ÷ 147,00 = 17,687074… → 17,6871 ; 70 h × 17,6871 = 1 238,097 → 1 238,10 off the salary.
        $this->assertRow($payslip, '1300', '70', '17.6871', '-1238.10');
        // Tenth: 29 000,00 × 12 ÷ 30 = 11 600,00 ; × 10 % = 1 160,00 < 1 238,10: the salary kept is paid, at the same rate.
        $this->assertRow($payslip, '1310', '70', '17.6871', '1238.10');
        self::assertSame('2600.00', (string) $payslip->gross->toDecimal());
    }

    /** November 2026 (20 working days with the 11th off, 140 h), 2 300,00, 42 h off sick kept at 90 %, 226,86 of daily allowances. */
    public function testSickPayAtTheRealRate(): void
    {
        $payslip = $this->payslip('2026-11-30', '2300.00', new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('42'), '1220' => BigDecimal::of('42')],
            amounts: ['1220' => Money::euros('226.86')],
            absenceMethod: AbsenceMethod::RealHours,
        ));

        // 2 300,00 ÷ 140,00 = 16,428571… → 16,4286 ; 42 h × 16,4286 = 690,0012 → 690,00 off.
        $this->assertRow($payslip, '1210', '42', '16.4286', '-690.00');
        // 16,4286 × 90 % = 14,78574 → 14,7857 ; × 42 h = 620,9994 → 621,00, less 226,86 = 394,14.
        $this->assertRow($payslip, '1220', '42', '14.7857', '394.14');
        // 2 300,00 − 690,00 + 394,14 = 2 004,14.
        self::assertSame('2004.14', (string) $payslip->gross->toDecimal());
        self::assertStringContainsString('hors un jour férié chômé', $payslip->row('1210')->explanation->rate ?? '');
    }

    /** The same month with the 11th worked (an inn, IDCC 1979): the figures do not move, the origin no longer says « chômé » (review 9D.R1). */
    public function testAHolidayWorkedIsNotSaidOff(): void
    {
        $payslip = $this->payslip('2026-11-30', '2300.00', new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('42')],
            absenceMethod: AbsenceMethod::RealHours,
            publicHolidays: ['2026-11-11' => PublicHolidayEntry::WorkedRest],
        ));

        $this->assertRow($payslip, '1210', '42', '16.4286', '-690.00');
        self::assertStringContainsString(', hors un jour férié) = ', $payslip->row('1210')->explanation->rate ?? '');
    }

    /** @return array{0: int, 1: int, 2: string, 3: string} */
    private function real(string $day, string $monthlyHours): array
    {
        $real = new PayslipMonth(new \DateTimeImmutable($day))->realHours(BigDecimal::of($monthlyHours));

        return [$real['days'], $real['holidays'], (string) $real['daily'], (string) $real['hours']];
    }

    private function payslip(string $day, string $salary, PayslipVariables $variables): Payslip
    {
        $employee = new PayslipEmployee('Kevin Brun', false, ContractType::Permanent, '151.67', Money::euros($salary));

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn($day), self::standardPlan(), self::establishment()));
    }

    private function assertRow(Payslip $payslip, string $code, string $hours, string $rate, string $amount): void
    {
        $row = $payslip->row($code);
        self::assertNotNull($row, 'No line '.$code);
        self::assertSame([$hours, PayslipUnit::Hours, $rate, PayslipUnit::EurosPerHour, $amount], [
            (string) $row->base,
            $row->baseUnit,
            (string) $row->employeeRate,
            $row->employeeRateUnit,
            (string) $row->employeeAmount->toDecimal(),
        ], 'Line '.$code);
    }
}
