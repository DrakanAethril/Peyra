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
 * The conventional sick pay capped at the net the employee would have received (step 9A.9b), under IDCC 3222, art. 35
 * (version of 19/01/2017): « le salarié ne pourra percevoir une somme, quelle qu'en soit la provenance, supérieure à la
 * rémunération nette qu'il aurait perçue s'il avait continué à travailler ». The net to pay before tax plus the IJSS net of
 * their CSG (6,2 %) and CRDS (0,5 %) - ameli.fr, read on 07/12/2026 - never exceeds the net before tax of the same month
 * without the arrest; the excess comes off the conventional rubriques, to the cent. Damien Fournier, N1 at 1 868,00,
 * seniority bonus 36,44, PAS 0,5 %, first payslip of the year to date. Expected amounts: case 42 of
 * reference/bulletins_4_3c.py, written from the texts, never read from the engine.
 */
final class PayslipSickPayNetCapTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAWholeMonthAtFullPayIsCappedAtTheNet(): void
    {
        // Arrest from 12/10 to 30/11/2026: November's 21 working days at 100 % (147 h × 12,3162 = 1 810,48), less 30 × 30,70
        // of IJSS = 889,48. Without the arrest the month's net before tax is 1 476,82; the IJSS net are 921,00 − 57,10 − 4,61
        // = 859,29; 164,52 come off 1221 (724,96): 617,53 + 859,29 = 1 476,82.
        $payslip = $this->november(new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('147'), '1221' => BigDecimal::of('147')],
            amounts: ['1221' => Money::euros('921.00')],
            sickLeaveFrom: new \DateTimeImmutable('2026-10-12'),
        ));

        $kept = $payslip->row('1221');
        self::assertNotNull($kept);
        self::assertSame(['147', '12.3162', '724.96'], [(string) $kept->base, (string) $kept->employeeRate, $this->amount($kept->employeeAmount)]);
        self::assertSame('agreement.idcc_3222.sick_pay', $kept->explanation->source?->key);
        self::assertStringContainsString('moins 164,52 € plafonnés au net', self::plain($kept->explanation->formula));
        $notes = self::plain(implode(' ', $kept->explanation->notes));
        self::assertStringContainsString('1 476,82 €', $notes);
        self::assertStringContainsString('617,53 €', $notes);
        self::assertStringContainsString('859,29 €', $notes);
        self::assertSame(['-1810.48', '36.44'], [$this->amount($payslip->row('1210')?->employeeAmount), $this->amount($payslip->row('1015')?->employeeAmount)]);
        // Gross 1 868,00 + 36,44 − 1 810,48 + 724,96 = 818,92; reduction C 0,3337 on a SMIC of 763,64: 273,27.
        self::assertSame(['818.92', '-273.27', '56.51'], [$this->amount($payslip->gross), $this->amount($payslip->row('2900')?->employerAmount), $this->amount($payslip->row('2200')?->employeeAmount)]);
        self::assertSame(['201.39', '106.18', '617.53', '669.67', '617.53', '3.35', '614.18', '925.10'], $this->totals($payslip));
    }

    public function testOctoberWithItsWaitingDaysStaysUnderTheNet(): void
    {
        // Case 40: 1 101,99 + 200,51 of IJSS net (214,90 − 13,32 − 1,07) stay under the 1 476,82 of a month worked.
        $payslip = $this->payslip('2026-10-31', new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('56'), '1221' => BigDecimal::of('35')],
            amounts: ['1221' => Money::euros('214.90')],
            sickLeaveFrom: new \DateTimeImmutable('2026-10-12'),
        ));

        self::assertSame(['216.17', '1101.99'], [$this->amount($payslip->row('1221')?->employeeAmount), $this->amount($payslip->totals->netBeforeTax)]);
        self::assertStringNotContainsString('plafonnés au net', (string) $payslip->row('1221')?->explanation->formula);
    }

    public function testTheLawIsNeverCut(): void
    {
        // The legal 90 % alone (1220) under the agreement: the cap is the clause's, it bounds what the clause pays.
        $payslip = $this->november(new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('147'), '1220' => BigDecimal::of('147')],
            amounts: ['1220' => Money::euros('921.00')],
            sickLeaveFrom: new \DateTimeImmutable('2026-10-12'),
        ));

        // 147 h × (12,3162 × 90 % = 11,0846) = 1 629,44, less 921,00 = 708,44, whatever the net.
        self::assertSame('708.44', $this->amount($payslip->row('1220')?->employeeAmount));
        self::assertStringNotContainsString('plafonnés au net', (string) $payslip->row('1220')?->explanation->formula);
    }

    public function testWithoutAgreementNothingIsCapped(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('1868.00'), BigDecimal::of('0.5'), new \DateTimeImmutable('2021-10-11'));
        $payslip = PayslipCalculator::calculate(new PayslipInput($employee, new PayslipVariables(
            quantities: ['1210' => BigDecimal::of('147'), '1220' => BigDecimal::of('147')],
            amounts: ['1220' => Money::euros('921.00')],
        ), self::regulatoryOn('2026-11-30'), self::demoPlan(), self::establishment(), PayslipYearToDate::none()));

        self::assertSame('708.44', $this->amount($payslip->row('1220')?->employeeAmount));
    }

    private function november(PayslipVariables $variables): Payslip
    {
        return $this->payslip('2026-11-30', $variables);
    }

    private function payslip(string $day, PayslipVariables $variables): Payslip
    {
        $employee = new PayslipEmployee('Damien Fournier', false, ContractType::Permanent, '151.67', Money::euros('1868.00'), BigDecimal::of('0.5'), new \DateTimeImmutable('2021-10-11'));
        $snapshot = self::withAgreement($day);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), PayslipAdjustments::none(), AgreementTerms::at(self::agreement(), $snapshot), 'N1', 'workers'));
    }

    /** @return list<string> employee's and employer's contributions, net social, net taxable, net before tax, tax, net to pay, cost */
    private function totals(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->netTaxable, $totals->netBeforeTax, $totals->withholdingTax, $totals->netPay, $totals->employerCost]);
    }

    /** The text with its narrow and non-breaking spaces read as spaces. */
    private static function plain(string $text): string
    {
        return str_replace(["\u{202F}", "\u{A0}"], ' ', $text);
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
