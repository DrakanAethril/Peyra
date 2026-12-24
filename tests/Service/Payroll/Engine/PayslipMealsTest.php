<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\ContractType;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * The meals of IDCC 1979 on a payslip (step 9D.3; art. 35 of the convention, Code du travail D3231-10 and D3231-13): each worth the
 * minimum garanti, 4,25 then 4,35 from 1 June 2026. The employee is the one of PayslipStructuralHoursTest: 2 047,55 for 39 hours a
 * week. Every amount is worked out from the texts, none read from the engine.
 */
final class PayslipMealsTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    public function testAMonthOfMealsProvided(): void
    {
        $payslip = $this->payslip('2026-07-31', ['1411' => '44', '1102' => '6', '1110' => '2']);

        // Two meals on each of the 22 working days of July (the 14th off): 44 × 4,35.
        self::assertSame(['44', '4.35', '191.40'], $this->line($payslip->row('1411')));
        self::assertSame('social.minimum_garanti', $payslip->row('1411')?->explanation->source?->key);
        // Overtime: (2 047,55 + 191,40) ÷ 151,67, the hours the base salary pays and not the 169 of the contract, = 14,7620.
        // × 1,10 = 16,2382, × 17,33 h = 281,408; × 1,20 = 17,7144, × 6 = 106,2864; × 1,50 = 22,1430, × 2 = 44,286.
        self::assertSame(['17.33', '16.2382', '281.41'], $this->line($payslip->row('1105')));
        self::assertSame(['6', '17.7144', '106.29'], $this->line($payslip->row('1102')));
        self::assertSame(['2', '22.1430', '44.29'], $this->line($payslip->row('1110')));
        self::assertStringContainsString('÷ 151,67', str_replace("\u{a0}", ' ', (string) $payslip->row('1105')?->explanation->rate));
        // The base salary's own rate is the contract's.
        self::assertSame(['151.67', '13.5000', '2047.55'], $this->line($payslip->row('1000')));
        // 2 047,55 + 281,41 + 106,29 + 44,29 + 191,40.
        self::assertSame('2670.94', $this->amount($payslip->gross));
        // Already eaten: the same amount comes off the net (4000).
        self::assertSame('-191.40', $this->amount($payslip->row('4000')?->employeeAmount));
        $totals = $payslip->totals;
        self::assertSame($this->amount($payslip->gross->minus($totals->employeeContributions)->minus(Money::euros('191.40'))), $this->amount($totals->netBeforeTax));
    }

    /** 35 hours: the thirty-sixth to the thirty-ninth on the same rate, (1 900,00 + 191,40) ÷ 151,67 = 13,7891, × 1,10 = 15,1680. */
    public function testAFullTimeOfThirtyFiveHours(): void
    {
        $payslip = $this->payslip('2026-07-31', ['1411' => '44', '1101' => '10'], hours: '151.67', salary: '1900.00');

        self::assertSame(['10', '15.1680', '151.68'], $this->line($payslip->row('1101')));
    }

    public function testTheMinimumGarantiIsReadOnThePayDay(): void
    {
        self::assertSame(['20', '4.25', '85.00'], $this->line($this->payslip('2026-05-31', ['1411' => '20'])->row('1411')));
        self::assertSame(['20', '4.35', '87.00'], $this->line($this->payslip('2026-06-30', ['1411' => '20'])->row('1411')));
        self::assertSame(['20', '4.25', '85.00'], $this->line($this->payslip('2026-05-31', ['1420' => '20'])->row('1420')));
        self::assertSame(['20', '4.35', '87.00'], $this->line($this->payslip('2026-06-30', ['1420' => '20'])->row('1420')));
    }

    /** An employee who is not fed: the same value, paid in money, in the base of the contributions and never taken back off the net. */
    public function testTheIndemnityOfMealsNotProvided(): void
    {
        $payslip = $this->payslip('2026-07-31', ['1420' => '44', '1102' => '6']);

        self::assertSame(['44', '4.35', '191.40'], $this->line($payslip->row('1420')));
        self::assertSame('agreement.idcc_1979.meal_benefit', $payslip->row('1420')?->explanation->source?->key);
        self::assertNull($payslip->row('4000'));
        // Overtime stays on the salary alone: 13,5000 × 1,10 = 14,85 and × 1,20 = 16,20. 2 047,55 + 257,35 + 97,20 + 191,40.
        self::assertSame(['14.8500', '16.2000'], [(string) $payslip->row('1105')?->employeeRate, (string) $payslip->row('1102')?->employeeRate]);
        self::assertSame('2593.50', $this->amount($payslip->gross));
        self::assertSame('2593.50', (string) $payslip->row('2210')?->base, 'Contributions are due on it.');
        self::assertSame($this->amount($payslip->gross->minus($payslip->totals->employeeContributions)), $this->amount($payslip->totals->netBeforeTax));
    }

    /**
     * An hour of absence comes off the salary, without the meals: they are counted day by day, and not due that day. January 2026:
     * 40 meals at 4,25 = 170,00; (2 047,55 + 170,00) ÷ 151,67 = 14,6209, × 1,10 = 16,0830, × 17,33 = 278,72 of structural pay;
     * (2 047,55 + 278,72) ÷ 169 = 13,7649, and never (2 326,27 + 170,00) ÷ 169 = 14,7708.
     */
    public function testAnAbsenceLeavesTheMealsOut(): void
    {
        $payslip = $this->payslip('2026-01-31', ['1411' => '40', '1210' => '7']);

        self::assertSame(['17.33', '16.0830', '278.72'], $this->line($payslip->row('1105')));
        self::assertSame(['7', '13.7649', '-96.35'], $this->line($payslip->row('1210')));
    }

    /**
     * No meal is due on leave (rép. min. n° 41224), so the tenth counts what they were worth (L3141-25): in the gross pay typed for
     * the months before, and in the last month's for the compensatory indemnity.
     */
    public function testTheTenthOfTheLeaveCountsTheMeals(): void
    {
        $leave = new PaidLeave('0', '10', '25', Money::euros('20000.00'));
        // The month's gross: 2 304,90 without a meal; 2 047,55 + 281,41 + 191,40 = 2 520,36 fed; 2 304,90 + 191,40 = 2 496,30 not fed.
        // (20 000,00 + the month's gross) × 10 ÷ 25, then × 10 %.
        foreach ([['8921.96', '892.20', []], ['9008.14', '900.81', ['1411' => '44']], ['8998.52', '899.85', ['1420' => '44']]] as [$share, $pay, $meals]) {
            $row = $this->payslip('2026-07-31', $meals, compensatory: $leave)->row('1320');
            self::assertSame([$share, $pay], [(string) $row?->base, $this->amount($row?->employeeAmount)]);
        }
    }

    /** The other conventions, and a dossier without one, have no value for a meal there: nothing is paid. */
    public function testNothingWithoutTheClause(): void
    {
        foreach (['3222', '0787', '1486', null] as $idcc) {
            $payslip = $this->payslip('2026-07-31', ['1411' => '44', '1420' => '44'], hours: '151.67', idcc: $idcc);
            self::assertNull($payslip->row('1411'));
            self::assertNull($payslip->row('1420'));
            self::assertNull($payslip->row('4000'));
        }
    }

    /** @param array<int|string, string> $entered */
    private function payslip(string $day, array $entered, string $hours = '169', string $salary = '2047.55', ?string $idcc = '1979', ?PaidLeave $compensatory = null): Payslip
    {
        $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, $hours, Money::euros($salary), BigDecimal::of('3'), new \DateTimeImmutable('2024-09-02'));
        $regulatory = null === $idcc ? self::regulatoryOn($day) : self::withAgreement($day, $idcc);
        $variables = new PayslipVariables(quantities: array_map(BigDecimal::of(...), $entered), absenceMethod: AbsenceMethod::AverageHours, compensatoryLeave: $compensatory);

        return PayslipCalculator::calculate(new PayslipInput($employee, $variables, $regulatory, self::demoPlan(true), new PayslipEstablishment('8.69', '2.1', null, '1979' === $idcc ? '169' : $hours), PayslipYearToDate::none(), agreement: null === $idcc ? null : AgreementTerms::at(self::agreement($idcc), $regulatory)));
    }

    /** @return list<string> */
    private function line(?PayslipRow $row): array
    {
        return null === $row ? [] : [(string) $row->base, (string) $row->employeeRate, $this->amount($row->employeeAmount)];
    }

    private function amount(?Money $money): string
    {
        return null === $money ? '' : (string) $money->toDecimal();
    }
}
