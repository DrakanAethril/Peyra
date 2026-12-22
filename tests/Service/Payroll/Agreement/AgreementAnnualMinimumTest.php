<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\AgreementAnnualMinimum;
use App\Service\Payroll\Agreement\AgreementMinimum;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\AgreementTrialPeriod;
use App\Service\Payroll\Agreement\Clause\MinimumWageClause;
use App\Service\Payroll\Agreement\Clause\TrialPeriodClause;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The annual conventional minimum of IDCC 787 (step 9B.2), read from the delivered file, on amounts worked out by hand from
 * art. 5.1.1.1 (164 points at the base value, the others at the hierarchical value) and the accords n° 47 (127,83 and 77,60
 * from 01/01/2024; indice 40: 46 454) and n° 48 (131,54 and 79,85 from 01/03/2026; indice 40: 47 801); and the trial period
 * of art. 6.1.
 */
final class AgreementAnnualMinimumTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    #[DataProvider('minima')]
    public function testTheMinimumOfALevel(string $day, string $level, string $annual, string $monthly, bool $smicApplies): void
    {
        $clause = self::clause($day);
        $minimum = AgreementMinimum::of($clause, $level, BigDecimal::of('151.67'), self::regulatoryOn($day)->decimal('social.smic_hourly'));

        self::assertSame($annual, (string) $clause->annualFor($level)?->toDecimal());
        self::assertSame($monthly, (string) $minimum?->amount->toDecimal());
        self::assertSame($smicApplies, $minimum?->smicApplies);
    }

    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function minima(): iterable
    {
        // 164 × 131,54 = 21 572,56 ; + 6 × 79,85 = 479,10. 1 837,64 ÷ 151,67 = 12,12 € : over 12,02, under 12,31 from June.
        yield '170 in March 2026' => ['2026-03-31', '170', '22051.66', '1837.64', false];
        yield '170 in June 2026, under the SMIC' => ['2026-06-30', '170', '22051.66', '1837.64', true];
        // 164 × 127,83 = 20 964,12 ; + 6 × 77,60 = 465,60. The accord n° 48 is not in force in February.
        yield '170 in February 2026, the values of 2024' => ['2026-02-28', '170', '21429.72', '1785.81', true];
        yield '170 in 2025' => ['2025-06-30', '170', '21429.72', '1785.81', true];
        // T02: + 286 × 77,60 = 22 193,60, then + 286 × 79,85 = 22 837,10.
        yield '450 in January 2026' => ['2026-01-31', '450', '43157.72', '3596.48', false];
        yield '450 in March 2026' => ['2026-03-31', '450', '44409.66', '3700.81', false];
        // T03: + 221 × 79,85 = 17 646,85.
        yield '385 in March 2026' => ['2026-03-31', '385', '39219.41', '3268.28', false];
        yield 'indice 40 in January 2026' => ['2026-01-31', 'IDX40', '46454.00', '3871.17', false];
        yield 'indice 40 in March 2026' => ['2026-03-31', 'IDX40', '47801.00', '3983.42', false];
    }

    public function testAPartTimeIsProrated(): void
    {
        // T05, 260 at 121,33 h: 29 238,16 ÷ 12 = 2 436,51 ; × 121,33 ÷ 151,67 = 1 949,1116.
        $minimum = AgreementMinimum::of(self::clause('2026-03-31'), '260', BigDecimal::of('121.33'), BigDecimal::of('12.02'));
        self::assertSame(194_911, $minimum?->amount->cents);
    }

    public function testAYearWorkedWhole(): void
    {
        // 450: (2 × 43 157,72 + 10 × 44 409,66) ÷ 12 = 44 201,0033.
        $year = self::year('450', [1 => '3850.00']);
        self::assertSame([4_420_100, 4_620_000, true], [$year->minimum->cents, $year->baseSalary->cents, $year->isMet()]);
        self::assertSame(['2026-01-01', '2026-12-31'], [$year->from->format('Y-m-d'), $year->to->format('Y-m-d')]);

        // 3 600 for two months, 3 680 for ten: 44 000,00, 201,00 short.
        $short = self::year('450', [1 => '3600.00', 3 => '3680.00']);
        self::assertSame([4_400_000, false], [$short->baseSalary->cents, $short->isMet()]);

        // 3 690 all year: under the twelfth from March (3 700,81), yet 44 280,00 over the year.
        self::assertTrue(self::year('450', [1 => '3690.00'])->isMet());
    }

    public function testAnEmployeeGoneOnThe30thOfJune(): void
    {
        // 330: 20 964,12 + 166 × 77,60 = 33 845,72 ; 21 572,56 + 166 × 79,85 = 34 827,66. (2 × 33 845,72 + 4 × 34 827,66) ÷ 12 = 17 250,1733.
        $gone = self::year('330', [1 => '2870.00'], leavesOn: '2026-06-30');
        self::assertSame([1_725_017, 1_722_000, false], [$gone->minimum->cents, $gone->baseSalary->cents, $gone->isMet()]);
        self::assertSame('2026-06-30', $gone->to->format('Y-m-d'));
    }

    public function testAMonthBegunOnTheWayCountsItsDays(): void
    {
        // T10, 170, from 05/01 to 30/06/2026: January 27 days of 31. Minimum (27/31 × 21 429,72 + 21 429,72 + 4 × 22 051,66) ÷ 12 = 10 691,7462 ;
        // salary 1 823,03 × 27/31 + 1 823,03 + 3 × 1 837,64 + 1 867,02 = 10 790,7703.
        $season = self::year('170', [1 => '1823.03', 3 => '1837.64', 6 => '1867.02'], hiredOn: '2026-01-05', leavesOn: '2026-06-30');
        self::assertSame([1_069_175, 1_079_077, true], [$season->minimum->cents, $season->baseSalary->cents, $season->isMet()]);
        self::assertSame('2026-01-05', $season->from->format('Y-m-d'));
    }

    public function testAYearPaidAtTheTwelfthToTheCentIsMet(): void
    {
        // 385 in 2025: 20 964,12 + 221 × 77,60 = 38 113,72 a year, 3 176,1433 a month ; 12 × 3 176,14 = 38 113,68.
        $clause = self::clause('2025-06-30');
        self::assertSame('38113.72', (string) $clause->annualFor('385')?->toDecimal());
        $met = self::year('385', [1 => '3176.14'], year: 2025);
        self::assertSame([3_811_372, 3_811_368, true], [$met->minimum->cents, $met->baseSalary->cents, $met->isMet()], 'Every payslip passed at its twelfth: four cents are the rounding’s.');
        self::assertFalse(self::year('385', [1 => '3176.13'], year: 2025)->isMet());
    }

    public function testAMonthlyFormHasNoYear(): void
    {
        $clause = AgreementTerms::at(self::agreement(), self::withAgreement('2026-12-31'))->minimumWage() ?? throw new \LogicException('3222 has minima.');
        self::assertFalse($clause->isAnnual());
        self::assertNull(AgreementAnnualMinimum::of([self::month($clause, 'N2E2', '1900.00', '2026-12-31', null, null)]));
        self::assertNull(AgreementAnnualMinimum::of([]));
    }

    public function testTheTrialPeriodFollowsTheCoefficient(): void
    {
        // Art. 6.1: two months under 330, three for the cadres, four for the members, renewable once for as long at most.
        $clause = AgreementTerms::at(self::agreement('0787'), self::withAgreement('2026-09-30', '0787'))->trialPeriod() ?? throw new \LogicException('787 has a trial period.');
        $propose = static fn (string $level): ?string => AgreementTrialPeriod::proposal($clause, self::agreement('0787')->getLevel($level)->category ?? '');
        self::assertSame('2 mois jusqu’au coefficient 329, renouvelable une fois (2 mois au plus)', $propose('280'));
        self::assertSame('3 mois, renouvelable une fois (3 mois au plus)', $propose('330'));
        self::assertSame('4 mois, renouvelable une fois (4 mois au plus)', $propose('IDX40'));

        self::assertNull(self::trialFault($clause, '330', '3 mois'));
        self::assertNotNull(self::trialFault($clause, '330', '4 mois'));
        self::assertNotNull(self::trialFault($clause, '280', '3 mois'));
    }

    private static function trialFault(TrialPeriodClause $clause, string $level, string $written): ?string
    {
        return AgreementTrialPeriod::fault($clause, self::agreement('0787')->getLevel($level)->category ?? '', 'Cadres', $written, new \DateTimeImmutable('2026-09-01'));
    }

    /** @param array<int, string> $salaries the base salary from each month on */
    private static function year(string $level, array $salaries, int $year = 2026, ?string $hiredOn = null, ?string $leavesOn = null): AgreementAnnualMinimum
    {
        $months = [];
        $salary = '';
        $last = null === $leavesOn ? 12 : (int) new \DateTimeImmutable($leavesOn)->format('n');
        for ($month = 1; $month <= $last; ++$month) {
            $salary = $salaries[$month] ?? $salary;
            $day = new \DateTimeImmutable(\sprintf('%d-%02d-01', $year, $month))->modify('last day of this month')->format('Y-m-d');
            $months[] = self::month(self::clause($day), $level, $salary, $day, $hiredOn, $leavesOn);
        }

        return AgreementAnnualMinimum::of($months) ?? throw new \LogicException('The level has an annual minimum.');
    }

    /** @return array{clause: MinimumWageClause, level: string, monthlyHours: BigDecimal, baseSalary: Money, from: \DateTimeImmutable, to: \DateTimeImmutable, presentDays: int, days: int} */
    private static function month(MinimumWageClause $clause, string $level, string $salary, string $day, ?string $hiredOn, ?string $leavesOn): array
    {
        $calendar = new PayslipMonth(new \DateTimeImmutable($day), null === $hiredOn ? null : new \DateTimeImmutable($hiredOn), null === $leavesOn ? null : new \DateTimeImmutable($leavesOn));

        return ['clause' => $clause, 'level' => $level, 'monthlyHours' => BigDecimal::of('151.67'), 'baseSalary' => Money::euros($salary), 'from' => $calendar->from, 'to' => $calendar->to, 'presentDays' => $calendar->presentDays, 'days' => $calendar->days];
    }

    private static function clause(string $day): MinimumWageClause
    {
        return AgreementTerms::at(self::agreement('0787'), self::withAgreement($day, '0787'))->minimumWage() ?? throw new \LogicException('787 has minima.');
    }
}
