<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The conventional sick pay on the payslip (step 9A.9a): rubriques 1221 and 1226 of the standard plan, under IDCC 3222 -
 * art. 35 (workers: from the 4th day, 100 % then 75 %, 45 + 45 days from 1 to 5 years of seniority, 90 + 60 days from 5
 * years; version of 19/01/2017) - in Menuiserie Vasseur's plan (complementary health 28,00 € a side), an N1 at the
 * minimum of 01/09/2026 (1 868,00) with the seniority bonus of 3 years (36,44), PAS 0,5 %, first payslip of the year to
 * date. The hours and the IJSS are entered; the rate is the clause's for the period the rubrique names, in the band of
 * the seniority on the arrest's first day. Expected amounts: cases 40 and 41 of reference/bulletins_4_3c.py, written
 * from the texts, never read from the engine.
 */
final class PayslipAgreementSickPayTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testFournierInOctoberUnderTheAgreement(): void
    {
        // Hired 11/10/2021, arrest 12-21/10/2026 (5 years on its first day): 56 h absent at 12,3162 = 689,71; 35 h kept at
        // 100 % = 431,07, less 7 × 30,70 of IJSS = 216,17.
        $employee = new PayslipEmployee('Damien Fournier', false, ContractType::Permanent, '151.67', Money::euros('1868.00'), BigDecimal::of('0.5'), new \DateTimeImmutable('2021-10-11'));
        $payslip = $this->payslip('2026-10-31', $employee, new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('56'), '1221' => BigDecimal::of('35')],
            amounts: ['1221' => Money::euros('214.90')],
            sickLeaveFrom: new \DateTimeImmutable('2026-10-12'),
        ));

        $kept = $payslip->row('1221');
        self::assertNotNull($kept);
        self::assertSame(['Maintien conventionnel maladie, première période', '35', '12.3162', '216.17'], [$kept->label, (string) $kept->base, (string) $kept->employeeRate, $this->amount($kept->employeeAmount)]);
        self::assertSame('agreement.idcc_3222.sick_pay', $kept->explanation->source?->key);
        self::assertStringContainsString('première période de la convention collective (IDCC 3222) pour 5 ans d’ancienneté au 12/10/2026', $kept->explanation->rate);
        self::assertSame(['36.44', '-689.71'], [$this->amount($payslip->row('1015')?->employeeAmount), $this->amount($payslip->row('1210')?->employeeAmount)]);
        // Gross 1 868,00 + 36,44 − 689,71 + 216,17 = 1 430,90; reduction (C 0,3509 on a SMIC of 1 360,89) 502,10.
        self::assertSame(['1430.90', '-502.10'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount)]);
        self::assertSame(['328.91', '139.99', '1101.99', '1171.57', '5.86', '1096.13', '1570.89'], $this->totals($payslip));
    }

    public function testTheLawWinsOnceTheFirstPeriodIsSpent(): void
    {
        // Hired 02/03/2023 (3 years 8 months), 45 days at 100 % spent: 75 % from the 4th day (1226, 14 h = 129,32 − 122,80
        // = 6,52), then the law's 90 % from the 8th (1220, 35 h = 387,96 − 153,50 = 234,46); 70 h absent = 862,13.
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('1868.00'), BigDecimal::of('0.5'), new \DateTimeImmutable('2023-03-02'));
        $payslip = $this->payslip('2026-11-30', $employee, new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('70'), '1220' => BigDecimal::of('35'), '1226' => BigDecimal::of('14')],
            amounts: ['1220' => Money::euros('153.50'), '1226' => Money::euros('122.80')],
            sickLeaveFrom: new \DateTimeImmutable('2026-11-02'),
        ));

        self::assertSame(['9.2372', '6.52'], [(string) $payslip->row('1226')?->employeeRate, $this->amount($payslip->row('1226')?->employeeAmount)]);
        self::assertStringContainsString('seconde période', (string) $payslip->row('1226')?->explanation->rate);
        self::assertSame(['11.0846', '234.46'], [(string) $payslip->row('1220')?->employeeRate, $this->amount($payslip->row('1220')?->employeeAmount)]);
        self::assertSame(['1283.29', '-446.84'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount)]);
        self::assertSame(['298.15', '131.90', '985.14', '1050.51', '5.25', '979.89', '1415.19'], $this->totals($payslip));
    }

    public function testNoRateWithoutTheSeniorityOfTheClause(): void
    {
        // Eight months on the arrest's first day: the clause gives nothing (twelve months required); hours entered on 1221
        // are refused, never paid at a rate nobody owes.
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('1868.00'), BigDecimal::of('0.5'), new \DateTimeImmutable('2026-02-02'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Rubrique 1221 : la convention collective (IDCC 3222) n’indemnise pas cette période');
        $this->payslip('2026-10-31', $employee, new PayslipVariables(quantities: ['1221' => BigDecimal::of('7')], sickLeaveFrom: new \DateTimeImmutable('2026-10-12')));
    }

    public function testWithoutAgreementTheRubriqueIsRefused(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('1868.00'), BigDecimal::of('0.5'), new \DateTimeImmutable('2021-10-11'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('le maintien conventionnel lit la clause');
        PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(quantities: ['1221' => BigDecimal::of('7')]), self::regulatoryOn('2026-10-31'), self::demoPlan(true), self::establishment(), PayslipYearToDate::none()));
    }

    /** @return list<string> employee's and employer's contributions, net social, net taxable, tax, net to pay, cost */
    private function totals(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
    }

    private function payslip(string $day, PayslipEmployee $employee, PayslipVariables $variables): Payslip
    {
        $snapshot = self::withAgreement($day);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), PayslipAdjustments::none(), AgreementTerms::at(self::agreement(), $snapshot), 'N1', 'workers'));
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
