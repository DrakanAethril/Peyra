<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\FiledHours;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipForcing;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The paid break of IDCC 2216 (step 9E.1; art. 5.2.1, b): 5 % of the hours of work, at the base rate, on a line of its own. It is pay of
 * the month - an absence takes its share of it - and no work: neither overtime nor SMIC of reference. Contributions and net are those
 * of `reference/bulletins_2216.py`, written from the texts; the lines are worked out by hand.
 */
final class PayslipPaidBreakTest extends TestCase
{
    use Agreement2216Fixture;

    /**
     * @param array<int|string, string>       $quantities
     * @param array<int|string, list<string>> $lines
     * @param list<string>                    $figures
     */
    #[DataProvider('months')]
    public function testAMonth(string $salary, string $hours, array $quantities, array $lines, array $figures): void
    {
        $payslip = $this->payslip('2026-07-31', $salary, $hours, $quantities);

        foreach ($lines as $code => $line) {
            self::assertSame($line, self::line($payslip, (string) $code), (string) $code);
        }
        self::assertSame($figures, self::figures($payslip));
    }

    /** @return iterable<string, array{string, string, array<int|string, string>, array<int|string, list<string>>, list<string>}> */
    public static function months(): iterable
    {
        // Level 4 B, 12,90: 151,67 × 5 % = 7,58 h.
        yield 'a full time' => ['1956.54', '151.67', [], ['1000' => ['151.67', '12.9000', '1956.54'], '1050' => ['7.58', '12.9000', '97.78'], '1051' => []],
            ['2054.32', '428.13', '287.92', '602.94', '0.2935', '1823.03', '1626.19', '1684.72', '50.54', '1575.65']];
        // Level 3 B, 12,25, 24 hours a week: 104 × 5 % = 5,20 h; SMIC 1 823,03 × 104 ÷ 151,67.
        yield '24 hours a week' => ['1274.00', '104', [], ['1050' => ['5.20', '12.2500', '63.70']],
            ['1337.70', '278.77', '131.31', '448.80', '0.3355', '1250.05', '1058.93', '1097.04', '32.91', '1026.02']];
        // Three days, 21 h: the salary and its break, 2 054,32 ÷ 151,67 = 13,5447 an hour.
        yield 'three days of absence' => ['1956.54', '151.67', ['1200' => '21'], ['1050' => ['7.58', '12.9000', '97.78'], '1200' => ['21', '13.5447', '-284.44']],
            ['1769.88', '368.84', '248.06', '519.46', '0.2935', '1570.61', '1401.04', '1451.46', '43.54', '1357.50']];
        // 30 hours a week and 16 complementary hours, 13 of them within the tenth: 16 × 5 % = 0,80 h more, without their premium.
        yield '16 complementary hours' => ['1592.50', '130', ['1120' => '13', '1130' => '3'],
            ['1050' => ['6.50', '12.2500', '79.63'], '1120' => ['13', '13.4750', '175.18'], '1130' => ['3', '15.3125', '45.94'], '1051' => ['0.80', '12.2500', '9.80']],
            ['1903.05', '371.59', '208.29', '616.97', '0.3242', '1754.88', '1531.46', '1379.33', '41.38', '1490.08']];
    }

    /** The leave is paid at the pay of the month, its break in it: 39 h × 2 054,32 ÷ 151,67. */
    public function testPaidLeaveKeepsIt(): void
    {
        $payslip = $this->payslip('2026-07-31', '1956.54', '151.67', variables: new PayslipVariables(paidLeave: new PaidLeave('39', '6', '30', Money::euros('15000.00')), absenceMethod: AbsenceMethod::AverageHours));

        self::assertSame(['39', '13.5447', '528.24'], self::line($payslip, '1310'));
        self::assertSame('2054.32', (string) $payslip->gross->toDecimal());
        self::assertStringContainsString('temps de pause compris', (string) $payslip->row('1310')?->explanation->rate);
    }

    /** Hired on the 16th: 15 days of 2 054,32 ÷ 31 come off. */
    public function testAMonthBegun(): void
    {
        self::assertSame(['15', '66.2684', '-994.03'], self::line($this->payslip('2026-07-31', '1956.54', '151.67', hiredOn: '2026-07-16'), '1230'));
    }

    /** What is forced on the line is what the payslip pays, absences included: (1 956,54 + 100,00) ÷ 151,67 = 13,5593. */
    public function testAForcedBreak(): void
    {
        $payslip = $this->payslip('2026-07-31', '1956.54', '151.67', ['1200' => '21'], PayslipAdjustments::none()->withForced(['1050' => new PayslipForcing(employeeAmount: Money::euros('100.00'))]));

        self::assertSame('13.5593', (string) $payslip->row('1200')?->employeeRate);
    }

    public function testNothingWithoutTheClause(): void
    {
        $plan = self::standardPlan(true);
        self::assertSame(['1050' => FiledHours::PaidBreak, '1051' => null], array_map(static fn (string $code): ?FiledHours => FiledHours::of(array_find($plan, static fn (PayrollItemSpec $spec): bool => $code === $spec->code) ?? throw new \LogicException()), ['1050' => '1050', '1051' => '1051']));
        self::assertNull(self::agreementTermsOf('3222')->paidBreak());
    }

    /** The source is the clause, and the line says why it is no work. */
    public function testItExplainsItself(): void
    {
        $line = $this->payslip('2026-07-31', '1956.54', '151.67')->row('1050')?->explanation;

        self::assertSame('agreement.idcc_2216.paid_break', $line?->source?->key);
        self::assertStringContainsString('5,00 % × 151,67 h, les heures du contrat', str_replace("\u{a0}", ' ', $line->base));
        self::assertStringContainsString('pas du travail effectif', $line->rate);
    }

    private static function agreementTermsOf(string $idcc): AgreementTerms
    {
        return AgreementTerms::at(self::agreement($idcc), self::withAgreement('2026-07-31', $idcc));
    }
}
