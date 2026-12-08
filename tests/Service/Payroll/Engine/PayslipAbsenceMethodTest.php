<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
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
 * working days (Monday to Friday, 7,00 h a day for 151,67 h); on the monthly hours, at the contract's hourly rate, as
 * every payslip made before. Every expected figure is worked out by hand in the comments, never copied from the engine.
 */
final class PayslipAbsenceMethodTest extends TestCase
{
    use StandardPlanFixture;

    public function testTheRealHoursOfAMonth(): void
    {
        // February 2026 starts on a Sunday: four whole weeks, 20 working days; March 2026, 22; a part time of 104 h
        // works 104 × 12 ÷ 52 = 24,00 h a week, 4,80 h a day.
        self::assertSame([20, '7.00', '140.00'], $this->real('2026-02-28', '151.67'));
        self::assertSame([22, '7.00', '154.00'], $this->real('2026-03-31', '151.67'));
        self::assertSame([22, '4.80', '105.60'], $this->real('2026-03-31', '104'));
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

    /** November 2026 (21 working days, 147 h), 2 300,00, 42 h off sick kept at 90 %, 226,86 of daily allowances. */
    public function testSickPayAtTheRealRate(): void
    {
        $payslip = $this->payslip('2026-11-30', '2300.00', new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('42'), '1220' => BigDecimal::of('42')],
            amounts: ['1220' => Money::euros('226.86')],
            absenceMethod: AbsenceMethod::RealHours,
        ));

        // 2 300,00 ÷ 147,00 = 15,646258… → 15,6463 ; 42 h × 15,6463 = 657,1446 → 657,14 off.
        $this->assertRow($payslip, '1210', '42', '15.6463', '-657.14');
        // 15,6463 × 90 % = 14,08167 → 14,0817 ; × 42 h = 591,4314 → 591,43, less 226,86 = 364,57.
        $this->assertRow($payslip, '1220', '42', '14.0817', '364.57');
        // 2 300,00 − 657,14 + 364,57 = 2 007,43.
        self::assertSame('2007.43', (string) $payslip->gross->toDecimal());
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function real(string $day, string $monthlyHours): array
    {
        $real = new PayslipMonth(new \DateTimeImmutable($day))->realHours(BigDecimal::of($monthlyHours));

        return [$real['days'], (string) $real['daily'], (string) $real['hours']];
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
