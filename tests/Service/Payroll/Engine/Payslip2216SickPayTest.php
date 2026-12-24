<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\SickLeaveNature;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The sick pay of IDCC 2216 on the payslip (step 9E.6): the net of the month for the days at 100 %, nine tenths of what the other days
 * bring for those at 90 %, less the daily allowances net of CSG and CRDS. An employee at 12,90, full time, more than a year in the
 * company. Figures of `reference/bulletins_2216.py`, which tries every cent.
 */
final class Payslip2216SickPayTest extends TestCase
{
    use Agreement2216Fixture;

    /** 133 h absent, all at 100 %: the net of the month, 1 620,44, less 830,00 of allowances net of 51,46 and 4,15. */
    public function testTheWholeNet(): void
    {
        $payslip = $this->sick(['1210' => '133', '1221' => '133'], ['1221' => '830.00']);

        self::assertSame('819.71', (string) $payslip->row('1221')?->employeeAmount->toDecimal());
        self::assertSame(['1072.58', '226.53', '153.93', '314.80', '0.2935', '951.82', '846.05', '876.71', '26.30', '819.75'], self::figures($payslip));
    }

    /** 77 h at 100 %, 56 h at 90 %: 59,83 less than the net of the month; the complement parted by the salary each period keeps. */
    public function testTwoPeriods(): void
    {
        $payslip = $this->sick(['1210' => '133', '1221' => '77', '1226' => '56'], ['1221' => '480.00', '1226' => '350.00']);

        self::assertSame(['449.59', '294.27'], [(string) $payslip->row('1221')?->employeeAmount->toDecimal(), (string) $payslip->row('1226')?->employeeAmount->toDecimal()]);
        self::assertSame(['996.73', '210.51', '143.05', '292.54', '0.2935', '884.51', '786.22', '814.71', '24.44', '761.78'], self::figures($payslip));
        self::assertStringContainsString('56,00 h à 90,00 % du net : 59,83 € en moins', str_replace("\u{a0}", ' ', implode(' ', $payslip->row('1226')->explanation->notes ?? [])));
    }

    /** The bonus of December is due whether the days are worked or not: without allowances, the net is that of the month worked. */
    public function testTheBonusOfDecemberIsNotGuaranteedTwice(): void
    {
        $bonus = $this->bonus('1956.54', '97.78');
        $variables = static fn (array $quantities): PayslipVariables => new PayslipVariables(quantities: array_map(BigDecimal::of(...), $quantities + ['1030' => '1']), sickLeaveFrom: new \DateTimeImmutable('2026-12-07'), absenceMethod: AbsenceMethod::AverageHours);
        $worked = $this->payslip('2026-12-31', '1956.54', '151.67', hiredOn: '2023-02-01', variables: $variables([]), bonus: $bonus);
        $sick = $this->payslip('2026-12-31', '1956.54', '151.67', hiredOn: '2023-02-01', variables: $variables(['1210' => '35', '1221' => '35']), bonus: $bonus);

        self::assertSame((string) $worked->totals->netBeforeTax->toDecimal(), (string) $sick->totals->netBeforeTax->toDecimal());
        self::assertNotNull($sick->row('1030'));
    }

    /** Two months in the company: nothing for an illness, the first band's 100 % for a work accident. */
    public function testAWorkAccident(): void
    {
        $payslip = $this->sick(['1210' => '35', '1221' => '35'], [], '2026-03-02', SickLeaveNature::WorkAccident);
        self::assertSame((string) $this->sick([], [], '2026-03-02')->totals->netBeforeTax->toDecimal(), (string) $payslip->totals->netBeforeTax->toDecimal());

        $this->expectExceptionMessage('n’indemnise pas cette période');
        $this->sick(['1210' => '35', '1221' => '35'], [], '2026-03-02');
    }

    /**
     * @param array<int|string, string> $hours
     * @param array<int|string, string> $allowances
     */
    private function sick(array $hours, array $allowances, string $hiredOn = '2023-02-01', SickLeaveNature $nature = SickLeaveNature::Illness): Payslip
    {
        return $this->payslip('2026-05-31', '1956.54', '151.67', hiredOn: $hiredOn, variables: new PayslipVariables(
            array_map(BigDecimal::of(...), $hours),
            array_map(Money::euros(...), $allowances),
            sickLeaveFrom: new \DateTimeImmutable('2026-05-04'),
            absenceMethod: AbsenceMethod::AverageHours,
            sickLeaveNature: $nature,
        ));
    }
}
