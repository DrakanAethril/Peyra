<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitGround;
use App\Enum\Payroll\ExitReason;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Engine\Severance;
use App\Service\Payroll\Exit\FinalSettlement;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The ruptures, the notice and the retirement (lot 4, step 4.8a). Every expected figure was calculated apart from
 * the engine by the decimal script reference/bulletins_4_3c.py (cases 20 to 29), from these rules: the notice the
 * employer waived is paid as the salary it replaces (L1234-5); a serious or gross misconduct pays neither notice nor
 * legal indemnity, the compensatory paid leave still (L1234-1, L1234-9, L3141-28); the legal indemnity's right is
 * read at the notification, its amount at the notice's end (F987); the part of an indemnity above the exemption
 * limits joins the gross pay (CSS L242-1 II 7°, L136-1-1, CGI 80 duodecies); a conventional termination of an
 * employee entitled to a pension is taxable whole, its exemption from contributions kept; a voluntary retirement
 * (D1237-1) and the damages of a fixed-term contract broken by the employer (L1243-4) are subject and taxable whole;
 * a mise à la retraite (L1237-7) is exempt like a dismissal, its tax limit five PASS, and costs the employer the
 * specific contribution (L137-12).
 */
final class PayslipRuptureCasesTest extends TestCase
{
    use StandardPlanFixture;

    /** Case 20: dismissal notified on 15/04/2026, notice to 14/06 waived from 16/05; in May, 16 days of 31 paid as the indemnity. */
    public function testTheNoticeWaivedIsPaidAsTheSalaryItReplaces(): void
    {
        $payslip = $this->payslip('2026-05-31', $this->dismissed(), PayslipVariables::none());

        // 2 500,00 ÷ 31 = 80,6452 ; 16 × 80,6452 = 1 290,32 taken off, paid back: the gross pay stays 2 500,00.
        $this->assertRow($payslip, '1240', '16', '80.6452', '-1290.32');
        $this->assertRow($payslip, '1340', '16', '80.6452', '1290.32');
        self::assertSame('2500.00', $this->amount($payslip->gross));
        self::assertSame(['551.72', '671.15', '1948.28', '2048.32', '83.98', '1864.30', '3171.15'], $this->figures($payslip));
    }

    /** Case 21: June, last day 14/06 (the notice's end), 14 days waived, 12 days of leave left; the legal indemnity on 7 years 3 months. */
    public function testTheLastPayslipOfANoticeWaived(): void
    {
        $variables = new PayslipVariables(compensatoryLeave: new PaidLeave('60', '12', '25', Money::euros('25000.00')), severance: new Severance(Money::euros('2500.00')));
        $payslip = $this->payslip('2026-06-30', $this->dismissed(), $variables);

        $this->assertRow($payslip, '1230', '16', '83.3333', '-1333.33');
        $this->assertRow($payslip, '1240', '14', '83.3333', '-1166.67');
        $this->assertRow($payslip, '1340', '14', '83.3333', '1166.67');
        // The tenth counts the compensatory notice: (25 000,00 + 1 166,67) × 12 ÷ 25 = 12 560,00 × 10 % = 1 256,00.
        $this->assertRow($payslip, '1320', '12560', '10', '1256.00');
        // 2 500,00 × 1/4 × 87 months ÷ 12 = 4 531,25, exempt whole.
        $this->assertRow($payslip, '3100', null, null, '4531.25');
        self::assertStringContainsString('7 ans 3 mois', $payslip->row('3100')->explanation->base ?? '');
        self::assertSame(['532.40', '1022.17', '1890.27', '1988.11', '81.51', '6340.01', '3444.84'], $this->figures($payslip));
    }

    /** Case 22: a serious misconduct in September 2025 - neither notice nor indemnity, the paid leave left paid. */
    public function testASeriousMisconductPaysTheLeaveOnly(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2200.00'), BigDecimal::of('2.9'), new \DateTimeImmutable('2020-01-01'), new \DateTimeImmutable('2025-09-12'), ExitReason::PersonalDismissal, new \DateTimeImmutable('2025-09-12'), exitGround: ExitGround::SeriousMisconduct, noticeWaivedFrom: new \DateTimeImmutable('2025-09-01'));
        $variables = new PayslipVariables(compensatoryLeave: new PaidLeave('70', '10', '20', Money::euros('21000.00')), severance: new Severance(Money::euros('2200.00')));
        $payslip = $this->payslip('2025-09-30', $employee, $variables);

        self::assertNull($payslip->row('3100'));
        self::assertNull($payslip->row('1340'));
        $this->assertRow($payslip, '1230', '18', '73.3333', '-1320.00');
        $this->assertRow($payslip, '1320', '10940', '10', '1094.00');
        self::assertSame(['440.07', '841.63', '1533.93', '1618.99', '46.95', '1486.98', '2815.63'], $this->figures($payslip));

        $gross = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2200.00'), BigDecimal::of('2.9'), new \DateTimeImmutable('2020-01-01'), new \DateTimeImmutable('2025-09-12'), ExitReason::PersonalDismissal, new \DateTimeImmutable('2025-09-12'), exitGround: ExitGround::GrossMisconduct);
        self::assertNull($this->payslip('2025-09-30', $gross, $variables)->row('3100'));
    }

    /** Case 23: eight months of seniority on the day the letter is sent, the amount on the seniority at the notice's end. */
    public function testEightMonthsAreReadAtTheNotification(): void
    {
        $legal = function (string $notified, string $last, string $day): string {
            $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2000.00'), BigDecimal::of('0'), new \DateTimeImmutable('2025-09-01'), new \DateTimeImmutable($last), ExitReason::PersonalDismissal, new \DateTimeImmutable($notified));

            return $this->amount($this->payslip($day, $employee, new PayslipVariables(severance: new Severance(Money::euros('2000.00'))))->row('3100')?->employeeAmount);
        };

        // Notified after 7 months, 8 months 19 days at the notice's end: nothing. After 8 months: 2 000 × 1/4 × 9 ÷ 12 = 375,00.
        self::assertSame(['null', '375.00'], [$legal('2026-04-20', '2026-05-19', '2026-05-31'), $legal('2026-05-02', '2026-06-01', '2026-06-30')]);
    }

    /** Case 24: a conventional termination of 120 000,00 in June 2025, partly subject to contributions. */
    public function testAConventionalTerminationPartlySubjectIn2025(): void
    {
        $payslip = $this->conventional('2025', '2015-01-01', '4000.00', '120000.00', '48000.00', '0');

        // Tax limit max(2 × 48 000, 60 000) = 96 000 ; contributions within 2 PASS = 94 200 ; 25 800 in the gross pay.
        $this->assertRow($payslip, '3110', null, null, '94200.00');
        $this->assertRow($payslip, '1510', null, null, '25800.00');
        self::assertSame('29800.00', $this->amount($payslip->gross));
        // CSG on 120 000 − min(10 666,67 legal, 94 200) = 109 333,33 ; the employer's 30 % on 94 200.
        $this->assertRow($payslip, '2830', '109333.33', '6.8', '7434.67');
        self::assertSame(['94200', '28260.00'], [(string) $payslip->row('2710')?->base?->strippedOfTrailingZeros(), $this->amount($payslip->row('2710')?->employerAmount)]);
        // The salary's CSG on 4 000,00 only (abated) ; tranche 2 = 29 800,00 − 3 925,00.
        $this->assertRow($payslip, '2800', '3958', '6.8', '269.14');
        self::assertSame('25875', (string) $payslip->row('2320')?->base?->strippedOfTrailingZeros());
        self::assertSame(['14121.46', '40490.20', '15678.54', '22994.66', '0.00', '109878.54', '70290.20'], $this->figures($payslip));
    }

    /** Case 25: the same in June 2026 - 2 PASS 96 120, the employer's 40 %. */
    public function testAConventionalTerminationPartlySubjectIn2026(): void
    {
        $payslip = $this->conventional('2026', '2016-01-01', '4000.00', '120000.00', '48000.00', '0');

        $this->assertRow($payslip, '3110', null, null, '96000.00');
        $this->assertRow($payslip, '1510', null, null, '24000.00');
        $this->assertRow($payslip, '2830', '109333.33', '6.8', '7434.67');
        self::assertSame('38400.00', $this->amount($payslip->row('2710')?->employerAmount));
        self::assertSame(['13937.73', '49972.54', '14062.27', '23178.39', '0.00', '110062.27', '77972.54'], $this->figures($payslip));
    }

    /** Case 26: an employee entitled to a pension, March 2026 - taxable whole, exempt from contributions within the limits. */
    public function testAConventionalTerminationOfAnEmployeeEntitledToAPension(): void
    {
        $payslip = $this->conventional('2026', '2010-01-01', '3000.00', '20000.00', '36000.00', '7.5', '2026-03-31', pension: true);

        // Legal 3 000 × (10/4 + 6,25/3) = 13 750,00 ; all 20 000 exempt from contributions, CSG on 6 250,00.
        $this->assertRow($payslip, '3110', null, null, '20000.00');
        self::assertNull($payslip->row('1510'));
        $this->assertRow($payslip, '2830', '6250', '6.8', '425.00');
        self::assertSame('8000.00', $this->amount($payslip->row('2710')?->employerAmount));
        // Net taxable + 20 000,00 − 425,00 of deductible CSG.
        self::assertSame(['1262.17', '9015.78', '1737.83', '22033.37', '1652.50', '20085.33', '12015.78'], $this->figures($payslip));
        self::assertStringContainsString("part imposable 20\u{202F}000,00", $payslip->totals->explanations['netTaxable']->base);
    }

    /** Case 27: a voluntary retirement in June 2025 after 21 years 10 months - a month and a half, wholly subject. */
    public function testAVoluntaryRetirement(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2800.00'), BigDecimal::of('3.5'), new \DateTimeImmutable('2003-09-01'), new \DateTimeImmutable('2025-06-30'), ExitReason::Retirement, new \DateTimeImmutable('2025-04-30'));
        $payslip = $this->payslip('2025-06-30', $employee, new PayslipVariables(severance: new Severance(Money::euros('2800.00'))));

        $this->assertRow($payslip, '1520', '2800', '1.5', '4200.00');
        $this->assertRow($payslip, '2800', '2779', '6.8', '188.97');
        $this->assertRow($payslip, '2830', '4200', '6.8', '285.60');
        self::assertNull($payslip->row('2710'));
        self::assertSame(['1469.89', '3037.76', '5530.11', '5760.51', '201.62', '5328.49', '10037.76'], $this->figures($payslip));
    }

    /** Case 28: a mise à la retraite in September 2026 after 30 years 9 months - the legal amount, exempt, 40 % for the employer. */
    public function testAMandatoryRetirement(): void
    {
        $payslip = $this->retired('2026', '1996-01-01', '5.3', null, null);

        $this->assertRow($payslip, '3120', null, null, '30133.33');
        self::assertNull($payslip->row('2830'));
        self::assertSame('12053.33', $this->amount($payslip->row('2710')?->employerAmount));
        self::assertSame(['697.61', '13193.52', '2502.39', '2622.38', '138.99', '32496.73', '16393.52'], $this->figures($payslip));
    }

    /** Case 28 bis: 300 000,00 agreed in September 2025 - the tax limit of five PASS (235 500), 2 PASS of contributions. */
    public function testAMandatoryRetirementAboveTheLimits(): void
    {
        $payslip = $this->retired('2025', '1995-01-01', '0', '300000.00', '200000.00');

        $this->assertRow($payslip, '3120', null, null, '94200.00');
        $this->assertRow($payslip, '1510', null, null, '205800.00');
        $this->assertRow($payslip, '2830', '269866.67', '6.8', '18350.93');
        self::assertSame('28260.00', $this->amount($payslip->row('2710')?->employerAmount));
        self::assertSame(['30491.51', '83584.15', '178508.49', '59119.54', '0.00', '272708.49', '292584.15'], $this->figures($payslip));
    }

    /**
     * Step 12.1: an amount forced on a line of the indemnity has the regime of the same amount agreed (CGI art. 80 duodecies,
     * CSS L242-1 II 7°, L136-1-1 III 5°, L137-12). Case 26 again, 13 750,00 legal forced to 20 000,00, entitled to a pension
     * or not: the figures of an indemnity agreed at 20 000,00.
     */
    public function testAForcedIndemnityHasTheRegimeOfItsAmount(): void
    {
        $forced = new PayslipAdjustments(forced: ['3110' => new PayslipForcing(employeeAmount: Money::euros('20000.00'))]);
        foreach ([true, false] as $pension) {
            $agreed = $this->conventional('2026', '2010-01-01', '3000.00', '20000.00', '36000.00', '7.5', '2026-03-31', $pension);
            $payslip = $this->conventional('2026', '2010-01-01', '3000.00', '13750.00', '36000.00', '7.5', '2026-03-31', $pension, $forced);
            $this->assertRow($payslip, '3110', null, null, '20000.00');
            $this->assertRow($payslip, '2830', '6250', '6.8', '425.00');
            self::assertSame('8000.00', $this->amount($payslip->row('2710')?->employerAmount));
            self::assertSame($this->figures($agreed), $this->figures($payslip));
        }

        // Taken off: neither CSG nor specific contribution, and nothing taxable, even for the pensioner.
        $without = $this->conventional('2026', '2010-01-01', '3000.00', '13750.00', '36000.00', '7.5', '2026-03-31', true, new PayslipAdjustments(removed: ['3110']));
        self::assertNull($without->row('2830'));
        self::assertNull($without->row('2710'));
        self::assertSame('2458.37', $this->amount($without->totals->netTaxable), 'Case 26 less 20 000,00 − 425,00.');
    }

    /** Case 28 forced to 40 000,00 against 30 133,33 legal: CSG on 9 866,67, 40 % of 40 000,00; under the legal amount, nothing above it. */
    public function testAForcedMandatoryRetirementAndAForcedDismissal(): void
    {
        $retired = $this->retired('2026', '1996-01-01', '5.3', null, '38400.00', new PayslipAdjustments(forced: ['3120' => new PayslipForcing(employeeAmount: Money::euros('40000.00'))]));
        $this->assertRow($retired, '2830', '9866.67', '6.8', '670.93');
        self::assertSame('16000.00', $this->amount($retired->row('2710')?->employerAmount));
        self::assertSame($this->figures($this->retired('2026', '1996-01-01', '5.3', '40000.00', '38400.00')), $this->figures($retired));

        // Case 21, 4 531,25 legal. Forced to 6 000,00 without the previous year's gross: the legal amount is exempt for sure,
        // 1 468,75 above it bears the CSG and is taxable less the CSG deductible on it (99,88): 1 988,11 + 1 368,87.
        $variables = new PayslipVariables(compensatoryLeave: new PaidLeave('60', '12', '25', Money::euros('25000.00')), severance: new Severance(Money::euros('2500.00')));
        $dismissed = fn (string $amount): Payslip => $this->payslip('2026-06-30', $this->dismissed(), $variables, new PayslipAdjustments(forced: ['3100' => new PayslipForcing(employeeAmount: Money::euros($amount))]));
        $this->assertRow($dismissed('6000.00'), '2830', '1468.75', '6.8', '99.88');
        self::assertNull($dismissed('6000.00')->row('2710'), 'No specific contribution on a dismissal.');
        self::assertSame('3356.98', $this->amount($dismissed('6000.00')->totals->netTaxable));
        self::assertNull($dismissed('3000.00')->row('2830'));
        self::assertSame('1988.11', $this->amount($dismissed('3000.00')->totals->netTaxable));
    }

    /**
     * Step 15.1: a line of indemnity added by hand while nothing is calculated - no reference salary typed, or nothing due.
     * 1520, wholly subject and taxable (F13965): 4 200,00 typed gives the figures of case 27.
     */
    public function testARetirementIndemnityAddedByHandIsWhollySubject(): void
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2800.00'), BigDecimal::of('3.5'), new \DateTimeImmutable('2003-09-01'), new \DateTimeImmutable('2025-06-30'), ExitReason::Retirement, new \DateTimeImmutable('2025-04-30'));
        $payslip = $this->payslip('2025-06-30', $employee, PayslipVariables::none(), $this->added('1520', '4200.00'));

        $this->assertRow($payslip, '1520', null, null, '4200.00');
        $this->assertRow($payslip, '2830', '4200', '6.8', '285.60');
        self::assertSame(['1469.89', '3037.76', '5530.11', '5760.51', '201.62', '5328.49', '10037.76'], $this->figures($payslip));
    }

    /**
     * Step 15.1: 3100, 3110 and 3120 added by hand. No legal amount is calculated, so nothing is under it: the CSG stands on the
     * whole (CSS L136-1-1 III 5°), the income tax exempts the greater of half the indemnity and twice the previous year's gross
     * (CGI art. 80 duodecies), the employer's contribution (L137-12) follows 3110 and 3120.
     */
    public function testAnExemptIndemnityAddedByHandBearsItsCsgAndItsTax(): void
    {
        // Seven months of seniority: no legal indemnity. June 2026, 2 500,00 of salary.
        $employee = static fn (ExitReason $reason, bool $pension = false): PayslipEmployee => new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2500.00'), BigDecimal::of('4.1'), new \DateTimeImmutable('2025-11-01'), new \DateTimeImmutable('2026-06-30'), $reason, new \DateTimeImmutable('2026-06-01'), pensionEntitled: $pension);
        $due = new PayslipVariables(severance: new Severance(Money::euros('2500.00')));
        $dismissed = $employee(ExitReason::PersonalDismissal);
        $without = $this->payslip('2026-06-30', $dismissed, $due);
        self::assertNull($without->row('3100'));
        self::assertNull($without->row('2830'));

        // 1 000,00: CSG and CRDS 6,8 % and 2,9 % = 68,00 + 29,00; 500,00 taxable less 6,8 % of it, 34,00.
        foreach ([$due, PayslipVariables::none()] as $variables) {
            $payslip = $this->payslip('2026-06-30', $dismissed, $variables, $this->added('3100', '1000.00'));
            $this->assertRow($payslip, '3100', null, null, '1000.00');
            $this->assertRow($payslip, '2830', '1000', '6.8', '68.00');
            self::assertSame('97.00', $this->amount($payslip->totals->employeeContributions->minus($without->totals->employeeContributions)));
            self::assertSame('466.00', $this->amount($payslip->totals->netTaxable->minus($without->totals->netTaxable)));
            self::assertNull($payslip->row('2710'), 'No specific contribution on a dismissal.');
            self::assertTrue($payslip->gross->equals($without->gross));
        }

        // The previous year's gross typed: twice 5 000,00 covers the whole, only the CSG is left.
        $known = $this->payslip('2026-06-30', $dismissed, new PayslipVariables(severance: new Severance(Money::euros('2500.00'), null, Money::euros('5000.00'))), $this->added('3100', '1000.00'));
        $this->assertRow($known, '2830', '1000', '6.8', '68.00');
        self::assertTrue($known->totals->netTaxable->equals($without->totals->netTaxable));

        // A conventional termination: 40 % for the employer; entitled to a pension, taxable whole: 1 000,00 − 68,00.
        foreach ([[false, '466.00'], [true, '932.00']] as [$pension, $taxable]) {
            $payslip = $this->payslip('2026-06-30', $employee(ExitReason::ConventionalTermination, $pension), PayslipVariables::none(), $this->added('3110', '1000.00'));
            $this->assertRow($payslip, '2830', '1000', '6.8', '68.00');
            self::assertSame('400.00', $this->amount($payslip->row('2710')?->employerAmount));
            self::assertSame($taxable, $this->amount($payslip->totals->netTaxable->minus($without->totals->netTaxable)));
        }
        self::assertSame('400.00', $this->amount($this->payslip('2026-06-30', $employee(ExitReason::MandatoryRetirement), PayslipVariables::none(), $this->added('3120', '1000.00'))->row('2710')?->employerAmount));

        // Added, nothing typed yet: a line with nothing on it.
        $empty = $this->payslip('2026-06-30', $dismissed, $due, new PayslipAdjustments(added: ['3100']));
        self::assertNull($empty->row('2830'));
        self::assertSame($this->figures($without), $this->figures($empty));
    }

    /**
     * Review 15.R: a line added beside the indemnity Peyra calculates counts with it, on every rubrique of the rupture. The dismissal of
     * case 21, 4 531,25 legal and exempt: 1520 beside it weighs what it weighs alone; 3110 goes above the legal amount.
     */
    public function testAnIndemnityAddedBesideTheOneCalculated(): void
    {
        $due = new PayslipVariables(severance: new Severance(Money::euros('2500.00')));
        $without = $this->payslip('2026-06-30', $this->dismissed(), $due);
        $this->assertRow($without, '3100', null, null, '4531.25');
        self::assertNull($without->row('2830'));

        // 1 000,00 wholly subject and taxable, like the same line when nothing is calculated.
        $alone = $this->payslip('2026-06-30', $this->dismissed(), PayslipVariables::none(), $this->added('1520', '1000.00'));
        $beside = $this->payslip('2026-06-30', $this->dismissed(), $due, $this->added('1520', '1000.00'));
        $this->assertRow($beside, '3100', null, null, '4531.25');
        $this->assertRow($beside, '2830', '1000', '6.8', '68.00');
        self::assertStringContainsString('comptent avec celle que Peyra calcule', $beside->row('2830')->explanation->base ?? '');
        self::assertSame($this->amount($alone->totals->netTaxable), $this->amount($beside->totals->netTaxable));
        self::assertSame($this->amount($alone->totals->employeeContributions), $this->amount($beside->totals->employeeContributions));
        self::assertSame('4531.25', $this->amount($beside->totals->netBeforeTax->minus($alone->totals->netBeforeTax)));

        // 5 531,25 in all, half of it under the legal amount, which stays the exempt part: 1 000,00 bears the CSG and the tax (− 68,00);
        // the specific contribution on the conventional line alone, 40 %.
        $above = $this->payslip('2026-06-30', $this->dismissed(), $due, $this->added('3110', '1000.00'));
        $this->assertRow($above, '2830', '1000', '6.8', '68.00');
        self::assertSame('932.00', $this->amount($above->totals->netTaxable->minus($without->totals->netTaxable)));
        self::assertSame('400.00', $this->amount($above->row('2710')?->employerAmount));

        // A voluntary retirement, 4 200,00 calculated (case 27), and 3100 typed beside it: the CSG on 5 200,00, 500,00 more taxable less 34,00.
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2800.00'), BigDecimal::of('3.5'), new \DateTimeImmutable('2003-09-01'), new \DateTimeImmutable('2025-06-30'), ExitReason::Retirement, new \DateTimeImmutable('2025-04-30'));
        $retired = $this->payslip('2025-06-30', $employee, new PayslipVariables(severance: new Severance(Money::euros('2800.00'))), $this->added('3100', '1000.00'));
        $this->assertRow($retired, '1520', '2800', '1.5', '4200.00');
        $this->assertRow($retired, '2830', '5200', '6.8', '353.60');
        self::assertSame('6226.51', $this->amount($retired->totals->netTaxable), '5 760,51 + 466,00');

        // 1510 alone: gross pay nothing exempts, like 1520.
        $subject = $this->payslip('2026-06-30', $this->dismissed(), PayslipVariables::none(), $this->added('1510', '1000.00'));
        $this->assertRow($subject, '2830', '1000', '6.8', '68.00');
        self::assertSame($this->figures($alone), $this->figures($subject));
    }

    /** Case 29: a fixed-term contract to 31/08/2026 broken by the employer on 12/06 - its indemnity and the salary to the term. */
    public function testAFixedTermContractBrokenByTheEmployer(): void
    {
        $variables = new PayslipVariables(amounts: ['1500' => Money::euros('6300.00')]);
        $payslip = $this->payslip('2026-06-30', $this->brokenFixedTerm(ExitGround::EmployerInitiative), $variables);

        $this->assertRow($payslip, '1230', '18', '70', '-1260.00');
        // 10 % × (6 300,00 + 840,00) = 714,00 ; damages 18 × 70,0000 + 2 100,00 + 2 100,00 = 5 460,00.
        $this->assertRow($payslip, '1500', '7140', '10', '714.00');
        $this->assertRow($payslip, '1530', null, null, '5460.00');
        $this->assertRow($payslip, '2830', '5460', '6.8', '371.28');
        self::assertSame(['1447.15', '3092.37', '5566.85', '5798.28', '121.76', '5445.09', '10106.37'], $this->figures($payslip));

        foreach ([null, ExitGround::SeriousMisconduct, ExitGround::GrossMisconduct] as $ground) {
            $other = $this->payslip('2026-06-30', $this->brokenFixedTerm($ground), $variables);
            self::assertSame([null, null], [$other->row('1500'), $other->row('1530')]);
        }

        // The compensatory paid leave stays due, whatever the misconduct (L3141-28): (6 300,00 + 840,00) × 10 %, above 8,5 working days
        // kept (49,58 h, 686,47), and the receipt names it alone.
        $last = $this->payslip('2026-06-30', $this->brokenFixedTerm(ExitGround::GrossMisconduct), new PayslipVariables(compensatoryLeave: new PaidLeave('49.58', '8.5', '8.5', Money::euros('6300.00'))));
        $this->assertRow($last, '1320', '7140', '10', '714.00');
        self::assertSame(['1320 714.00'], array_map(static fn (array $sum): string => ('Indemnité compensatrice de congés payés' === $sum['label'] ? '1320' : $sum['label']).' '.$sum['amount']->toDecimal(), FinalSettlement::of($last, self::demoPlan())->indemnities));
    }

    /** The standard plan carries each new base once; the refusal of an indemnity partly subject is gone. */
    public function testTheStandardPlanCarriesTheNewCases(): void
    {
        $bases = [];
        foreach (self::standardPlan() as $spec) {
            $bases[$spec->base->value][] = $spec->code;
        }

        self::assertSame([['1240', '1340'], ['1510'], ['1520'], ['1530'], ['3120']], [$bases['notice_pay'], $bases['severance_subject'], $bases['retirement_departure'], $bases['fixed_term_damages'], $bases['mandatory_retirement']]);
        self::assertCount(66, self::standardPlan(), implode(' ', array_map(static fn (PayrollItemSpec $spec): string => $spec->code, self::standardPlan())));
    }

    private function added(string $code, string $amount): PayslipAdjustments
    {
        return new PayslipAdjustments(added: [$code], forced: [$code => new PayslipForcing(employeeAmount: Money::euros($amount))]);
    }

    private function dismissed(): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('2500.00'), BigDecimal::of('4.1'), new \DateTimeImmutable('2019-03-01'), new \DateTimeImmutable('2026-06-14'), ExitReason::PersonalDismissal, new \DateTimeImmutable('2026-04-15'), noticeWaivedFrom: new \DateTimeImmutable('2026-05-16'));
    }

    private function brokenFixedTerm(?ExitGround $ground): PayslipEmployee
    {
        return new PayslipEmployee('CDD', false, ContractType::FixedTerm, '151.67', Money::euros('2100.00'), BigDecimal::of('2.1'), new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-06-12'), ExitReason::EarlyTermination, new \DateTimeImmutable('2026-06-05'), new \DateTimeImmutable('2026-08-31'), $ground);
    }

    private function conventional(string $year, string $hired, string $salary, string $agreed, string $previous, string $tax, ?string $last = null, bool $pension = false, ?PayslipAdjustments $adjustments = null): Payslip
    {
        $last ??= $year.'-06-30';
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros($salary), BigDecimal::of($tax), new \DateTimeImmutable($hired), new \DateTimeImmutable($last), ExitReason::ConventionalTermination, new \DateTimeImmutable($year.'-02-15'), pensionEntitled: $pension);

        return $this->payslip($last, $employee, new PayslipVariables(severance: new Severance(Money::euros($salary), Money::euros($agreed), Money::euros($previous))), $adjustments);
    }

    private function retired(string $year, string $hired, string $tax, ?string $agreed, ?string $previous, ?PayslipAdjustments $adjustments = null): Payslip
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('3200.00'), BigDecimal::of($tax), new \DateTimeImmutable($hired), new \DateTimeImmutable($year.'-09-30'), ExitReason::MandatoryRetirement, new \DateTimeImmutable($year.'-07-31'));

        return $this->payslip($year.'-09-30', $employee, new PayslipVariables(severance: new Severance(Money::euros('3200.00'), null === $agreed ? null : Money::euros($agreed), null === $previous ? null : Money::euros($previous))), $adjustments);
    }

    private function payslip(string $day, PayslipEmployee $employee, PayslipVariables $variables, ?PayslipAdjustments $adjustments = null): Payslip
    {
        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, self::regulatoryOn($day), self::demoPlan(), self::establishment(), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none()));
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
