<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\PayrollBase;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The annual bonus of IDCC 2216 on the payslip of December (step 9E.3; art. 3.6): a month of November's base pay with its break, or the
 * twelfth of the year's when more than ten days of absence are entered. The general reductions are those of
 * `reference/bulletins_2216.py`, the lines are worked out by hand.
 */
final class PayslipAnnualBonusTest extends TestCase
{
    use Agreement2216Fixture;

    /** 30 hours a week: 1 592,50 and 6,50 h of break, 79,63. */
    public function testAMonthOfBasePayAndItsBreak(): void
    {
        $payslip = $this->payslip('2026-12-31', '1592.50', '130', bonus: $this->bonus('1592.50', '79.63'));

        self::assertSame(['1672.13', '100', '1672.13'], self::line($payslip, '1030'));
        self::assertSame('3344.26', (string) $payslip->gross->toDecimal());
        $line = $payslip->row('1030')?->explanation;
        self::assertSame('agreement.idcc_2216.annual_bonus', $line?->source?->key);
        self::assertStringContainsString('Salaire de base de novembre 2026 : 1 592,50 €, et son temps de pause : 79,63 €.', self::plain($line->base));
        self::assertStringContainsString('après 12 mois d’ancienneté', $line->rate);
    }

    /** The year's general reduction is made again with the bonus: 0,2725 of 21 737,69 is 5 923,52, less than the 6 171,00 already made. */
    public function testTheGeneralReductionGivesSomeBack(): void
    {
        $payslip = $this->payslip('2026-12-31', '1592.50', '130', yearToDate: self::year('18393.43', '17188.16', '6171.00'), bonus: $this->bonus('1592.50', '79.63'));

        self::assertSame(['-247.48', '0.2725', '1562.56'], \array_slice(self::figures($payslip), 3, 3));
        self::assertSame('247.48', (string) $payslip->row('2900')?->employerAmount?->toDecimal());
    }

    /** Ten days change nothing; beyond, 23 229,65 ÷ 12 = 1 935,80; without the year's pay the payslip is refused. */
    public function testMoreThanTenDaysOfAbsenceMakeItATwelfth(): void
    {
        $payslip = fn (string $days, string $year = ''): array => self::line($this->payslip('2026-12-31', '1956.54', '151.67', variables: new PayslipVariables(['1030' => BigDecimal::of($days)], '' === $year ? [] : ['1030' => Money::euros($year)], absenceMethod: AbsenceMethod::AverageHours), bonus: $this->bonus('1956.54', '97.78')), '1030');

        self::assertSame(['2054.32', '100', '2054.32'], $payslip('10'));
        self::assertSame(['2054.32', '100', '2054.32'], $payslip('10', '23229.65'), 'The year’s pay is not read within the ten days.');
        self::assertSame(['1935.80', '100', '1935.80'], $payslip('15', '23229.65'));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Prime annuelle : avec 15,00 jours d’absence, plus que les 10 de la convention, elle est le douzième du brut de base des douze mois, à saisir dans les éléments du mois.');
        $payslip('15');
    }

    /** A driver has no paid break: the line taken off the payslip, the bonus stands on the base salary alone. */
    public function testWithoutTheBreakOfThePayslip(): void
    {
        $payslip = $this->payslip('2026-12-31', '1956.54', '151.67', adjustments: PayslipAdjustments::none()->withRemoved('1050'), bonus: $this->bonus('1956.54', '97.78'));

        self::assertSame(['1956.54', '100', '1956.54'], self::line($payslip, '1030'));
    }

    /** Nothing in a month without a bonus; and the tenth of the leave left on 31 December does not count it, nor the next year's (PaidLeaveProvisions). */
    public function testItStaysOutOfTheTenthOfTheLeave(): void
    {
        self::assertSame([], self::line($this->payslip('2026-11-30', '1956.54', '151.67'), '1030'));

        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '151.67', Money::euros('1956.54'), BigDecimal::of('3'), new \DateTimeImmutable('2020-09-01'), new \DateTimeImmutable('2026-12-31'), ExitReason::Resignation);
        $variables = new PayslipVariables(compensatoryLeave: new PaidLeave('70', '10', '15', Money::euros('30000.00')), absenceMethod: AbsenceMethod::AverageHours);
        // (30 000,00 + 2 054,32) × 10 ÷ 15 = 21 369,55; × 10 % = 2 136,96: December's bonus is not in it.
        $payslip = $this->payslip('2026-12-31', '', '', variables: $variables, employee: $employee, bonus: $this->bonus('1956.54', '97.78'));

        self::assertSame('2054.32', self::line($payslip, '1030')[2]);
        self::assertTrue(PayrollBase::AnnualBonus->isOutsideLeaveTenth());
        self::assertSame('2136.96', self::line($payslip, '1320')[2]);
    }

    private static function year(string $gross, string $smic, string $reduction): PayslipYearToDate
    {
        return new PayslipYearToDate(gross: Money::euros($gross), ceiling: Money::euros('44055.00'), smic: Money::euros($smic), generalReduction: Money::euros($reduction));
    }

    private static function plain(string $text): string
    {
        return str_replace(["\u{202F}", "\u{A0}"], ' ', $text);
    }
}
