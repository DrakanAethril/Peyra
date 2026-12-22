<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Payroll\Payslip\PayslipLineCells;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The seniority bonus in points (rubrique 1015) and the voluntary retirement of IDCC 787 on the payslip (step 9B.3; art. 5.1.2
 * and 6.2.4.1 of the basic text, points of the agreements no 47 and 48). Menuiserie Vasseur's plan (complementary health
 * 28,00 € a side), first payslip of the year. The whole payslips come from reference/bulletins_787.py, written from the
 * texts and never read from the engine; the other amounts are worked out by hand here.
 */
final class PayslipAgreementPointsTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testThreeYearsInJanuaryOnTheFormerPoint(): void
    {
        $payslip = $this->payslip('2026-01-31', $this->employee('2950.00', '2022-09-05', '6.0'));

        $bonus = $payslip->row('1015');
        self::assertSame(['Prime d’ancienneté conventionnelle', '31.96'], [$bonus?->label, $this->amount($bonus?->employeeAmount)]);
        self::assertStringContainsString('3 × 127,83', (string) $bonus?->explanation->formula);
        self::assertStringContainsString('383,49', (string) $bonus?->explanation->formula);
        self::assertSame('agreement.idcc_0787.seniority_bonus', $bonus?->explanation->source?->key);
        self::assertSame(['2981.96', '652.17', '1004.18', '2329.79', '146.61', '2183.18'], $this->figures($payslip));
    }

    public function testFifteenYearsOnThePointOfMarch(): void
    {
        $payslip = $this->payslip('2026-03-31', $this->employee('2650.00', '2010-02-01', '5.1'));

        self::assertSame('164.43', $this->amount($payslip->row('1015')?->employeeAmount));
        self::assertSame(['2814.43', '617.26', '893.89', '2197.17', '117.62', '2079.55'], $this->figures($payslip));
    }

    public function testAPartTimeContract(): void
    {
        // 98,66 × 121,33 ÷ 151,67 = 78,92.
        $payslip = $this->payslip('2026-03-31', $this->employee('1984.00', '2014-05-19', '2.1', '121.33'));

        self::assertSame('78.92', $this->amount($payslip->row('1015')?->employeeAmount));
        self::assertStringContainsString('121,33', (string) $payslip->row('1015')?->explanation->formula);
        self::assertSame(['2062.92', '460.63', '589.04', '1602.29', '35.49', '1566.80'], $this->figures($payslip));
    }

    public function testFourUnpaidDaysLeaveItWhole(): void
    {
        $payslip = $this->payslip('2026-03-31', $this->employee('2650.00', '2010-02-01', '5.1'), new PayslipVariables(quantities: ['1200' => BigDecimal::of('28')], unpaidDays: 4));

        self::assertSame(['-489.22', '164.43'], [$this->amount($payslip->row('1200')?->employeeAmount), $this->amount($payslip->row('1015')?->employeeAmount)]);
        self::assertStringContainsString('n’est pas réduite', implode(' ', $payslip->row('1015')->explanation->notes ?? []));
        self::assertSame(['2325.21', '515.29', '754.32', '1809.92', '97.15', '1712.77'], $this->figures($payslip));
    }

    public function testEightUnpaidDaysReduceItLikeTheSalary(): void
    {
        // 164,43 × 56 ÷ 151,67 = 60,71 off: 103,72.
        $payslip = $this->payslip('2026-03-31', $this->employee('2650.00', '2010-02-01', '5.1'), new PayslipVariables(quantities: ['1200' => BigDecimal::of('56')], unpaidDays: 10));

        self::assertSame(['-978.44', '103.72'], [$this->amount($payslip->row('1200')?->employeeAmount), $this->amount($payslip->row('1015')?->employeeAmount)]);
        self::assertSame(['1775.28', '400.68', '574.18', '1374.60', '74.15', '1300.45'], $this->figures($payslip));

        // On the month's real hours, 22 days of 7 h in March 2026: 164,43 × 56 ÷ 154 = 59,79 off.
        $real = $this->payslip('2026-03-31', $this->employee('2650.00', '2010-02-01', '5.1'), new PayslipVariables(quantities: ['1200' => BigDecimal::of('56')], unpaidDays: 10, absenceMethod: AbsenceMethod::RealHours));
        self::assertSame(['-963.64', '104.64'], [$this->amount($real->row('1200')?->employeeAmount), $this->amount($real->row('1015')?->employeeAmount)]);
    }

    public function testASickLeaveWhoseSalaryIsKeptLeavesItWhole(): void
    {
        $employee = $this->employee('2650.00', '2010-02-01', '5.1');
        // 98 h of sickness, 63 h kept: 35 h unpaid, five days.
        $kept = $this->payslip('2026-04-30', $employee, new PayslipVariables(quantities: ['1210' => BigDecimal::of('98'), '1220' => BigDecimal::of('63')]));
        self::assertSame('164.43', $this->amount($kept->row('1015')?->employeeAmount));
        // Nothing kept: fourteen days - 164,43 × 98 ÷ 151,67 = 106,24 off.
        $unpaid = $this->payslip('2026-04-30', $employee, new PayslipVariables(quantities: ['1210' => BigDecimal::of('98')]));
        self::assertSame('58.19', $this->amount($unpaid->row('1015')?->employeeAmount));
        // The whole month: none.
        self::assertNull($this->payslip('2026-04-30', $employee, new PayslipVariables(quantities: ['1210' => BigDecimal::of('151.67')]))->row('1015'));
    }

    public function testItAddsToTheCompanyBonusAndAsksForNoLevel(): void
    {
        // 5 % of 2 650,00 = 132,50, and the whole conventional bonus.
        $payslip = $this->payslip('2026-03-31', $this->employee('2650.00', '2010-02-01', '5.1'), new PayslipVariables(rates: ['1010' => BigDecimal::of('5')]), null);

        self::assertSame(['132.50', '164.43'], [$this->amount($payslip->row('1010')?->employeeAmount), $this->amount($payslip->row('1015')?->employeeAmount)]);
    }

    public function testAContractEndingDuringTheMonth(): void
    {
        // Last day 15/09/2026: 15 days of 30 outside the contract, 164,43 × 15 ÷ 30 = 82,22 off.
        $payslip = $this->payslip('2026-09-30', $this->employee('2100.00', '2001-06-11', '4.3', leavesOn: '2026-09-15', reason: ExitReason::Resignation));
        self::assertSame('82.21', $this->amount($payslip->row('1015')?->employeeAmount));
        // Three years on 20/09/2026, after the last day: none.
        self::assertNull($this->payslip('2026-09-30', $this->employee('2100.00', '2023-09-20', '4.3', leavesOn: '2026-09-15', reason: ExitReason::Resignation))->row('1015'));
    }

    public function testAVoluntaryRetirementAtTwentyFiveYears(): void
    {
        // The agreement: (2 100,00 + 164,43) × 2,5 = 5 661,08, whatever the legal reference salary entered; the law: 2 200,00 × 1,5 = 3 300,00.
        $payslip = $this->payslip('2026-09-30', $this->employee('2100.00', '2001-06-11', '4.3', leavesOn: '2026-09-30', reason: ExitReason::Retirement), new PayslipVariables(severance: new Severance(Money::euros('2200.00'))));

        $row = $payslip->row('1520');
        self::assertSame('5661.08', $this->amount($row?->employeeAmount));
        self::assertStringContainsString('Indemnité légale de départ à la retraite : 2', (string) $row?->explanation->base);
        self::assertStringContainsString('dernier salaire mensuel brut', (string) $row?->explanation->base);
        self::assertStringContainsString('La plus forte est versée : la conventionnelle', (string) $row?->explanation->base);
        self::assertSame('agreement.idcc_0787.retirement_indemnity', $row?->explanation->source?->key);
        self::assertSame(['7925.51', '1656.47', '3442.44', '6269.04', '280.64', '5988.40'], $this->figures($payslip));
    }

    /** The line of a voluntary retirement is a salary times a number of months: forcing either makes its amount again (step 9B.10b). */
    public function testForcingTheRetirementLineMakesItsAmountAgain(): void
    {
        $retired = $this->employee('2100.00', '2001-06-11', '4.3', leavesOn: '2026-09-30', reason: ExitReason::Retirement);
        $variables = new PayslipVariables(severance: new Severance(Money::euros('2200.00')));
        $line = function (PayslipForcing $forcing) use ($retired, $variables): array {
            $payslip = $this->payslip('2026-09-30', $retired, $variables, adjustments: new PayslipAdjustments(forced: ['1520' => $forcing]));
            $row = $payslip->row('1520');

            return [(string) $row?->base, (string) $row?->employeeRate, $this->amount($row?->employeeAmount), $this->amount($payslip->gross)];
        };

        // (2 100,00 + 164,43) × 2,5 = 5 661,075 → 5 661,08, and the salary and its seniority bonus, 2 264,43.
        self::assertSame(['2264.43', '2.5', '5661.08', '7925.51'], $line(new PayslipForcing()));
        // The law's month and a half: 2 264,43 × 1,5 = 3 396,645 → 3 396,65.
        self::assertSame(['2264.43', '1.5', '3396.65', '5661.08'], $line(new PayslipForcing(employeeRate: BigDecimal::of('1.5'))));
        // 2 311,23 × 2,5 = 5 778,075 → 5 778,08.
        self::assertSame(['2311.23', '2.5', '5778.08', '8042.51'], $line(new PayslipForcing(base: BigDecimal::of('2311.23'))));
        // 2 311,23 × 1,5 = 3 466,845 → 3 466,85.
        self::assertSame(['2311.23', '1.5', '3466.85', '5731.28'], $line(new PayslipForcing(base: BigDecimal::of('2311.23'), employeeRate: BigDecimal::of('1.5'))));
        // An amount forced is taken as it is, and its cell stays open to give it up.
        self::assertSame(['2264.43', '2.5', '4000.00', '6264.43'], $line(new PayslipForcing(employeeAmount: Money::euros('4000.00'))));
        $payslip = $this->payslip('2026-09-30', $retired, $variables, adjustments: new PayslipAdjustments(forced: ['1520' => new PayslipForcing(employeeAmount: Money::euros('4000.00'))]));
        self::assertSame(['base', 'employeeRate', 'employeeAmount'], PayslipLineCells::open($payslip->row('1520') ?? throw new \LogicException('No line 1520.'), null));
    }

    /** What is forced on that line is what the CSG and the income tax stand on, as if it had been calculated so (review 9B.R1). */
    public function testTheCsgAndTheTaxFollowTheRetirementLineForced(): void
    {
        $retired = $this->employee('2100.00', '2001-06-11', '4.3', leavesOn: '2026-09-30', reason: ExitReason::Retirement);
        $variables = new PayslipVariables(severance: new Severance(Money::euros('2200.00')));
        $with = fn (PayslipAdjustments $adjustments): Payslip => $this->payslip('2026-09-30', $retired, $variables, adjustments: $adjustments);

        $forced = $with(new PayslipAdjustments(forced: ['1520' => new PayslipForcing(employeeAmount: Money::euros('4000.00'))]));
        self::assertSame('4000', (string) $forced->row('2830')?->base?->strippedOfTrailingZeros());
        // 4 000,00 × 6,8 %.
        self::assertSame('272.00', $this->amount($forced->row('2830')?->employeeAmount));
        // The indemnity adds to the net taxable its amount less the contributions but for the CSG and the CRDS that are not deductible.
        $calculated = $with(PayslipAdjustments::none());
        self::assertSame('5661.08', (string) $calculated->row('2830')?->base);
        self::assertStringContainsString("part imposable 4\u{202F}000,00", $forced->totals->explanations['netTaxable']->base);
        self::assertTrue($forced->totals->netTaxable->compareTo($calculated->totals->netTaxable) < 0);

        // The line taken off, nothing is left of the indemnity: the payslip of the salary alone.
        $without = $with(new PayslipAdjustments(['1520']));
        self::assertNull($without->row('2830'));
        $alone = $this->payslip('2026-09-30', $retired);
        self::assertSame($this->figures($alone), $this->figures($without));
    }

    private function employee(string $salary, string $hiredOn, string $withholding, string $hours = '151.67', ?string $leavesOn = null, ?ExitReason $reason = null): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, ContractType::Permanent, $hours, Money::euros($salary), BigDecimal::of($withholding), new \DateTimeImmutable($hiredOn), null === $leavesOn ? null : new \DateTimeImmutable($leavesOn), $reason);
    }

    private function payslip(string $day, PayslipEmployee $employee, PayslipVariables $variables = new PayslipVariables(), ?string $level = '280', ?PayslipAdjustments $adjustments = null): Payslip
    {
        $snapshot = self::withAgreement($day, '0787');

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $snapshot, self::demoPlan(true), self::establishment(), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none(), AgreementTerms::at(self::agreement('0787'), $snapshot), $level, 'employees'));
    }

    /** @return list<string> gross, employee and employer contributions, net social, tax, net paid */
    private function figures(Payslip $payslip): array
    {
        $totals = $payslip->totals;

        return array_map($this->amount(...), [$payslip->gross, $totals->employeeContributions, $totals->employerContributions, $totals->netSocial, $totals->withholdingTax, $totals->netPay]);
    }

    private function amount(?Money $money): string
    {
        return null === $money ? 'null' : (string) $money->toDecimal();
    }
}
