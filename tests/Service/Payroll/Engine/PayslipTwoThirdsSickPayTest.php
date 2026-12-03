<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The sick pay of the second period (lot 4, step 4.8b): after the days at 90 %, the next ones at « deux tiers de
 * cette même rémunération » (code du travail D1226-1 2°). As for the first period, the hours kept and the daily
 * allowances of those days are entered on the rubrique (1225): hours × (hourly rate × 2 ÷ 3, four decimals), less
 * the allowances, never below zero. Neither the seniority nor the waiting days are read. Every expected figure was
 * calculated apart from the engine by the decimal script reference/bulletins_4_3c.py (cases 30 to 32), which
 * takes two thirds exactly.
 */
final class PayslipTwoThirdsSickPayTest extends TestCase
{
    use StandardPlanFixture;

    /** November 2026, 2 300,00, off sick all month: 42 h still at 90 % (226,86), then 120 h at two thirds (907,44). */
    public function testAMonthAt90PercentThenTwoThirds(): void
    {
        $payslip = $this->payslip('2026-11-30', $this->employee('2300.00', '2.9'), new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('151.67'), '1220' => BigDecimal::of('42'), '1225' => BigDecimal::of('120')],
            amounts: ['1220' => Money::euros('226.86'), '1225' => Money::euros('907.44')],
        ));

        // Hourly 2 300,00 ÷ 151,67 = 15,1645 ; the whole month absent: 151,67 × 15,1645 = 2 300,00.
        $this->assertRow($payslip, '1210', '151.67', '15.1645', '-2300.00');
        // 90 %: 13,6481 × 42 = 573,22, less 226,86 = 346,36.
        $this->assertRow($payslip, '1220', '42', '13.6481', '346.36');
        // Two thirds: 15,1645 × 2 ÷ 3 = 10,10967 → 10,1097 ; × 120 = 1 213,16, less 907,44 = 305,72.
        $this->assertRow($payslip, '1225', '120', '10.1097', '305.72');
        self::assertSame('652.08', $this->amount($payslip->gross));
        // SMIC of reference 1 823,03 × 652,08 ÷ 2 300,00 = 516,85 ; C 0,2170, 141,50.
        self::assertSame(['4005.00', '516.85', '0.2170', '141.50'], [$this->amount($payslip->yearToDate->ceiling), $this->amount($payslip->generalReduction?->smic), (string) $payslip->generalReduction?->coefficient, $this->amount($payslip->generalReduction?->amount)]);
        self::assertSame(['166.61', '166.33', '485.47', '532.86', '15.45', '470.02', '818.41'], $this->figures($payslip));
        $explanation = $payslip->row('1225')->explanation ?? null;
        self::assertStringContainsString('907,44', $explanation->formula ?? '');
        self::assertSame('second_period_rate', $explanation->source->path ?? null);
    }

    /** September 2025, 1 950,00 + 3 %, 15 days off sick: 35 h at 90 % (160,25), then 70 h at two thirds (320,50). */
    public function testA2025MonthAt90PercentThenTwoThirds(): void
    {
        $payslip = $this->payslip('2025-09-30', $this->employee('1950.00', '1.3'), new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('105'), '1220' => BigDecimal::of('35'), '1225' => BigDecimal::of('70')],
            amounts: ['1220' => Money::euros('160.25'), '1225' => Money::euros('320.50')],
            rates: ['1010' => BigDecimal::of('3')],
        ));

        // Hourly 1 950,00 ÷ 151,67 = 12,8569 ; 105 h absent = 1 349,97 ; 90 %: 11,5712 × 35 = 404,99 − 160,25.
        $this->assertRow($payslip, '1210', '105', '12.8569', '-1349.97');
        $this->assertRow($payslip, '1220', '35', '11.5712', '244.74');
        // Two thirds: 12,8569 × 2 ÷ 3 = 8,57127 → 8,5713 ; × 70 = 599,99, less 320,50 = 279,49.
        $this->assertRow($payslip, '1225', '70', '8.5713', '279.49');
        self::assertSame('1182.76', $this->amount($payslip->gross));
        // SMIC 1 801,80 × (1 950,00 − 1 349,97 + 244,74 + 279,49) ÷ 1 950,00 = 1 038,82 ; reduced health and family rates.
        self::assertSame(['1038.82', '0.2157', '255.12'], [$this->amount($payslip->generalReduction?->smic), (string) $payslip->generalReduction?->coefficient, $this->amount($payslip->generalReduction?->amount)]);
        self::assertSame(['277.20', '187.17', '905.56', '968.07', '12.58', '892.98', '1369.93'], $this->figures($payslip));
    }

    /** March 2026, 2 000,00: 49 h at two thirds (430,76) under 438,80 of allowances and provident benefits: nothing added. */
    public function testTheSecondPeriodIsNeverNegative(): void
    {
        $payslip = $this->payslip('2026-03-31', $this->employee('2000.00', '0'), new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('70'), '1225' => BigDecimal::of('49')],
            amounts: ['1225' => Money::euros('438.80')],
        ));

        // 13,1865 × 2 ÷ 3 = 8,7910 ; 49 × 8,7910 = 430,76 < 438,80.
        $this->assertRow($payslip, '1225', '49', '8.791', '0.00');
        self::assertSame('1076.94', $this->amount($payslip->gross));
        self::assertSame(['255.15', '151.26', '821.79', '881.29', '0.00', '821.79', '1228.20'], $this->figures($payslip));
        self::assertNotEmpty($payslip->row('1225')->explanation->notes ?? []);
    }

    private function employee(string $salary, string $withholding): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros($salary), BigDecimal::of($withholding));
    }

    private function payslip(string $day, PayslipEmployee $employee, PayslipVariables $variables): Payslip
    {
        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn($day), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));
    }

    /** @return list<string> employee and employer contributions, net social, net taxable, tax, net paid, employer's cost */
    private function figures(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }

    private function assertRow(Payslip $payslip, string $code, ?string $base, ?string $rate, string $amount): void
    {
        $row = $payslip->row($code);
        self::assertNotNull($row, 'No line '.$code);
        self::assertSame([$base, $rate, $amount], [
            null === $row->base ? null : (string) $row->base->strippedOfTrailingZeros(),
            null === $row->employeeRate ? null : (string) $row->employeeRate->strippedOfTrailingZeros(),
            (string) $row->employeeAmount->toDecimal(),
        ], 'Line '.$code);
    }
}
