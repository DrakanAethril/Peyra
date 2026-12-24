<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The branch's provident scheme of IDCC 2216 (step 9E.4; art. 13.9, avenant n° 69): 0,31 % by the employer and 0,25 % by the
 * employee, on the tranches 1 and 2, for the non-executives alone, from the month they reach one year. Ceiling of 2026: 4 005,00.
 * Whole payslips: `reference/bulletins_2216.py`.
 */
final class PayslipBranchProvident2216Test extends TestCase
{
    use Agreement2216Fixture;

    /** @param list<string>|null $expected */
    #[DataProvider('hires')]
    public function testItIsDueFromTheMonthOfTheYear(string $hiredOn, ContractType $contract, ?array $expected): void
    {
        self::assertSame($expected, self::provident($this->payslip('2026-07-31', '1956.54', '151.67', hiredOn: $hiredOn, contract: $contract), '2052'));
    }

    /** @return iterable<string, array{string, ContractType, list<string>|null}> */
    public static function hires(): iterable
    {
        // 2 054,32 × 0,25 % = 5,1358; × 0,31 % = 6,3684.
        $due = ['2054.32', '0.25', '5.14', '0.31', '6.37'];
        yield 'a year on 31 July' => ['2025-07-31', ContractType::Permanent, $due];
        yield 'a year on 1 August' => ['2025-08-01', ContractType::Permanent, null];
        yield 'an apprentice of two years' => ['2024-09-01', ContractType::Apprenticeship, $due];
    }

    /** 5 000,00 and 7,58 h of break at 32,9663: 5 249,88, 1 244,88 of it above the ceiling. */
    public function testBothTranches(): void
    {
        $payslip = $this->payslip('2026-07-31', '5000.00', '151.67', hiredOn: '2020-09-01');

        self::assertSame(['4005.00', '0.25', '10.01', '0.31', '12.42'], self::provident($payslip, '2052'));
        self::assertSame(['1244.88', '0.25', '3.11', '0.31', '3.86'], self::provident($payslip, '2054'));
        self::assertNull($payslip->row('2050'));
        $line = $payslip->row('2052')?->explanation;
        self::assertSame('agreement.idcc_2216.provident', $line?->source?->key);
    }

    /** The executives' is the ANI's: 1,50 % of the tranche 1 by the employer, nothing of the branch's in it. */
    public function testAnExecutive(): void
    {
        $payslip = $this->payslip('2026-07-31', '5000.00', '151.67', executive: true, hiredOn: '2020-09-01');

        self::assertNull($payslip->row('2052'));
        self::assertNull($payslip->row('2054'));
        self::assertSame(['1.5', '60.08'], [(string) $payslip->row('2050')?->employerRate?->strippedOfTrailingZeros(), (string) $payslip->row('2050')?->employerAmount?->toDecimal()]);
    }

    /**
     * December with the annual bonus, the year's general reduction made again, the provident contribution on the whole gross pay.
     *
     * @param array{string, string} $contract     base salary and hours
     * @param array{string, string, string} $before the gross pay, SMIC and reduction of the eleven months
     * @param array{string, string} $absences     days entered and the year's base pay
     * @param list<string>          $figures
     */
    #[DataProvider('decembers')]
    public function testDecember(array $contract, string $break, array $before, array $absences, array $figures): void
    {
        $variables = new PayslipVariables('' === $absences[0] ? [] : ['1030' => BigDecimal::of($absences[0])], '' === $absences[1] ? [] : ['1030' => Money::euros($absences[1])]);
        $payslip = $this->payslip('2026-12-31', $contract[0], $contract[1], hiredOn: '2020-09-01', variables: $variables, bonus: $this->bonus($contract[0], $break),
            yearToDate: new PayslipYearToDate(gross: Money::euros($before[0]), ceiling: Money::euros('44055.00'), smic: Money::euros($before[1]), generalReduction: Money::euros($before[2])));

        self::assertSame($figures, self::figures($payslip));
    }

    /** @return iterable<string, array{array{string, string}, string, array{string, string, string}, array{string, string}, list<string>}> */
    public static function decembers(): iterable
    {
        yield '30 hours a week' => [['1592.50', '130'], '79.63', ['18393.43', '17188.16', '6171.00'], ['', ''],
            ['3344.26', '706.32', '1708.93', '-247.48', '0.2725', '1562.56', '2637.94', '2733.53', '82.01', '2555.93']];
        yield 'a twelfth, after fifteen days of absence in July' => [['1956.54', '151.67'], '97.78', ['21175.33', '18791.26', '6214.96'], ['15', '23229.65'],
            ['3990.12', '842.73', '1986.91', '-243.20', '0.2373', '1823.03', '3147.39', '3261.43', '97.84', '3049.55']];
    }

    /** @return list<string>|null base, employee's rate and amount, employer's; null without the line */
    private static function provident(Payslip $payslip, string $code): ?array
    {
        $row = $payslip->row($code);

        return null === $row ? null : [(string) $row->base?->toScale(2), (string) $row->employeeRate?->strippedOfTrailingZeros(), (string) $row->employeeAmount->toDecimal(), (string) $row->employerRate?->strippedOfTrailingZeros(), (string) $row->employerAmount?->toDecimal()];
    }
}
