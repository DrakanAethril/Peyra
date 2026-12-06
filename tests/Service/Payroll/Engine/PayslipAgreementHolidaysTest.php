<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The holiday bonus and the public holiday worked on the payslip (step 9A.7): rubriques 1350 and 1150 of the standard
 * plan, under IDCC 3222 - art. 21 (« une prime de vacances d'un montant de 20 % de l'indemnité de congés payés »,
 * version of 19/01/2017) and art. 25 (hours worked on a public holiday raised by 100 % of the usual hourly rate, no
 * cumulation with overtime but for 1 May) -, in Menuiserie Vasseur's plan (complementary health 28,00 € a side), an
 * N3E2 hired on 01/09/2024 (no conventional seniority bonus yet), first payslip of the year to date. Expected amounts:
 * cases 36 to 39 of reference/bulletins_4_3c.py, written from the texts, never read from the engine.
 */
final class PayslipAgreementHolidaysTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAugustThreeWeeksOfLeaveAndTheBonus(): void
    {
        // 105 h, 15 days of 25, reference 25 620,00: tenth 1 537,20 against 105 × 13,8458 = 1 453,81; bonus 20 % = 307,44.
        $payslip = $this->payslip('2026-08-31', $this->employee('2100.00'), new PayslipVariables(paidLeave: new PaidLeave('105', '15', '25', Money::euros('25620.00'))));

        self::assertSame(['-1453.81', '1537.20'], [$this->amount($payslip->row('1300')?->employeeAmount), $this->amount($payslip->row('1310')?->employeeAmount)]);
        $bonus = $payslip->row('1350');
        self::assertNotNull($bonus);
        self::assertSame(['Prime de vacances', '1537.20', '20', '307.44'], [$bonus->label, (string) $bonus->base, (string) $bonus->employeeRate, $this->amount($bonus->employeeAmount)]);
        self::assertSame('agreement.idcc_3222.holiday_bonus', $bonus->explanation->source?->key);
        self::assertStringContainsString('1310', $bonus->explanation->base);
        // Gross 2 100,00 − 1 453,81 + 1 537,20 + 307,44 = 2 490,83; reduction (RGDU, C 0,1737) 432,66.
        self::assertSame(['2490.83', '-432.66'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount)]);
        self::assertSame(['549.82', '664.32', '1941.01', '2040.80', '42.86', '1898.15', '3155.15'], $this->totals($payslip));
    }

    public function testTheYearEndClosureWhereTheSalaryKeptWins(): void
    {
        // 35 h, 5 days of 25, reference 22 000,00: kept 484,60 against the tenth 440,00; bonus 96,92.
        $payslip = $this->payslip('2026-12-31', $this->employee('2100.00'), new PayslipVariables(paidLeave: new PaidLeave('35', '5', '25', Money::euros('22000.00'))));

        self::assertSame(['484.60', '96.92'], [$this->amount($payslip->row('1310')?->employeeAmount), $this->amount($payslip->row('1350')?->employeeAmount)]);
        self::assertSame(['2196.92', '-539.78'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount)]);
        self::assertSame(['488.56', '431.06', '1708.36', '1799.77', '37.80', '1670.56', '2627.98'], $this->totals($payslip));
    }

    public function testTheBonusStaysOutOfTheTenthOfTheCompensatoryLeave(): void
    {
        // Resignation, last day 31/08/2026: 70 h taken (10 days of 25, reference 25 200,00): 1 008,00, bonus 201,60; 5 days
        // left (35 h): the tenth on 25 200,00 + the month without the bonus (2 138,79) = 27 338,79 × 5 ÷ 25 = 5 467,76 → 546,78
        // (with the bonus it would be 550,81), against 484,60 kept.
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2100.00'), BigDecimal::of('2.1'), new \DateTimeImmutable('2024-09-01'), new \DateTimeImmutable('2026-08-31'), ExitReason::Resignation, new \DateTimeImmutable('2026-07-31'));
        $payslip = $this->payslip('2026-08-31', $employee, new PayslipVariables(paidLeave: new PaidLeave('70', '10', '25', Money::euros('25200.00')), compensatoryLeave: new PaidLeave('35', '5', '25', Money::euros('25200.00'))));

        self::assertSame(['1008.00', '201.60', '546.78'], [$this->amount($payslip->row('1310')?->employeeAmount), $this->amount($payslip->row('1350')?->employeeAmount), $this->amount($payslip->row('1320')?->employeeAmount)]);
        self::assertSame(['2887.17', '-324.52'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount)]);
        self::assertSame(['632.41', '942.53', '2254.76', '2365.83', '49.68', '2205.08', '3829.70'], $this->totals($payslip));
    }

    public function testAPublicHolidayWorked(): void
    {
        // 7 h on 14 July 2026, 2 400,00: 15,8238 × 100 % = 15,8238; 7 × 15,8238 = 110,77.
        $payslip = $this->payslip('2026-07-31', $this->employee('2400.00', '3.5'), new PayslipVariables(quantities: ['1150' => BigDecimal::of('7')]));

        $holiday = $payslip->row('1150');
        self::assertNotNull($holiday);
        self::assertSame(['Majoration jour férié travaillé', '7', '15.8238', '110.77'], [$holiday->label, (string) $holiday->base, (string) $holiday->employeeRate, $this->amount($holiday->employeeAmount)]);
        self::assertSame('agreement.idcc_3222.public_holidays', $holiday->explanation->source?->key);
        self::assertStringContainsString('100,00', $holiday->explanation->rate);
        self::assertStringContainsString('Pas de cumul', implode(' ', $holiday->explanation->notes));
        self::assertNull($payslip->row('2910'), 'Not overtime: no employee reduction on it.');
        self::assertSame(['2510.77', '-426.33'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount)]);
        self::assertSame(['553.96', '679.20', '1956.81', '2057.16', '72.00', '1884.81', '3189.97'], $this->totals($payslip));
    }

    public function testTheBonusReadsTheLeavePayAsThePayslipPaysIt(): void
    {
        // 1310 forced at 1 600,00: 20 % = 320,00.
        $payslip = $this->payslip('2026-08-31', $this->employee('2100.00'), new PayslipVariables(paidLeave: new PaidLeave('105', '15', '25', Money::euros('25620.00'))), new PayslipAdjustments(forced: ['1310' => new PayslipForcing(employeeAmount: Money::euros('1600.00'))]));

        self::assertSame(['1600.00', '320.00'], [$this->amount($payslip->row('1310')?->employeeAmount), $this->amount($payslip->row('1350')?->employeeAmount)]);
    }

    public function testADossierWithoutAgreementCalculatesAsBefore(): void
    {
        $employee = $this->employee('2100.00');
        $variables = new PayslipVariables(quantities: ['1150' => BigDecimal::of('7')], paidLeave: new PaidLeave('105', '15', '25', Money::euros('25620.00')), compensatoryLeave: new PaidLeave('35', '5', '25', Money::euros('25200.00')));
        // The plan of a dossier without agreement, and the same with the conventional rubriques (added by hand).
        $before = PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn('2026-08-31'), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));
        $after = PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn('2026-08-31'), self::demoPlan(true), self::establishment(), PayslipYearToDate::none()));

        self::assertNull($after->row('1350'));
        self::assertNull($after->row('1150'));
        self::assertSame(self::lines($before), self::lines($after));
    }

    /** @return list<string> employee's and employer's contributions, net social, net taxable, tax, net to pay, cost */
    private function totals(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
    }

    /** @return list<string> each line's code and amounts */
    private static function lines(Payslip $payslip): array
    {
        return array_map(static fn (PayslipRow $row): string => $row->code.' '.$row->employeeAmount->toDecimal().' '.$row->employerAmount?->toDecimal(), $payslip->rows);
    }

    private function employee(string $salary, string $withholding = '2.1'): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros($salary), BigDecimal::of($withholding), new \DateTimeImmutable('2024-09-01'));
    }

    private function payslip(string $day, PayslipEmployee $employee, PayslipVariables $variables, ?PayslipAdjustments $adjustments = null): Payslip
    {
        $snapshot = self::withAgreement($day);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), AgreementTerms::at(self::agreement(), $snapshot), 'N3E2'));
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
