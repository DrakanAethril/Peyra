<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\AgreementSeniority;
use App\Service\Payroll\Agreement\AgreementSeverance;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\RetirementIndemnityClause;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * IDCC 787 (basic text of 9 December 1974 as amended, read on 22 December 2026): art. 5.1.2, a seniority bonus of 3, 6, 9,
 * 12 or 15 times the base value of the point a year, after as many years, paid by monthly fractions - the point at
 * 127,83 (agreement no 47, from 01/01/2024) then 131,54 (no 48, from 01/03/2026); art. 6.2.4.1, a voluntary retirement of
 * half a month at 5 years plus a tenth of a month for each complete year beyond. Every amount worked out by hand.
 */
final class AgreementPointsTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** @return iterable<string, array{string, string, string, int, ?int, string}> hired, pay day, hours, years, threshold, amount */
    public static function bonuses(): iterable
    {
        // 127,83 × 3 = 383,49 a year; ÷ 12 = 31,9575.
        yield '3 years, January 2026' => ['2023-01-09', '2026-01-31', '151.67', 3, 3, '31.96'];
        // 131,54 × 3 = 394,62; ÷ 12 = 32,885. The anniversary falls in the month: due from that month.
        yield '3 years, September 2026' => ['2023-09-04', '2026-09-30', '151.67', 3, 3, '32.89'];
        yield 'the month before' => ['2023-09-04', '2026-08-31', '151.67', 2, null, '0.00'];
        // × 6 = 789,24, 65,77; × 9 = 1 183,86, 98,655; × 12 = 1 578,48, 131,54; × 15 = 1 973,10, 164,425.
        yield '6 years' => ['2020-03-02', '2026-03-31', '151.67', 6, 6, '65.77'];
        yield '9 years' => ['2016-09-01', '2026-03-31', '151.67', 9, 9, '98.66'];
        yield '12 years' => ['2013-05-06', '2026-03-31', '151.67', 12, 12, '131.54'];
        yield '15 years, last of February values' => ['2010-02-01', '2026-02-28', '151.67', 16, 15, '159.79'];
        yield '15 years' => ['2010-02-01', '2026-03-31', '151.67', 16, 15, '164.43'];
        yield '25 years: never more than 15 points' => ['2001-06-11', '2026-09-30', '151.67', 25, 15, '164.43'];
        // 28 h a week: 95,87 × 121,33 ÷ 151,67 = 76,692 in January; 24 h: 63,92 × 104 ÷ 151,67 = 43,829.
        yield 'part time, 28 h' => ['2014-05-19', '2026-01-31', '121.33', 11, 9, '76.69'];
        yield 'part time, 24 h' => ['2020-01-06', '2026-01-31', '104', 6, 6, '43.83'];
        // « Un forfait indépendant du nombre d'heures » for a full time: 39 h a week raise nothing.
        yield '39 hours' => ['2010-02-01', '2026-03-31', '169', 16, 15, '164.43'];
    }

    #[DataProvider('bonuses')]
    public function testTheBonusInPoints(string $hiredOn, string $payDay, string $hours, int $years, ?int $threshold, string $amount): void
    {
        $terms = $this->terms($payDay);
        $clause = $terms->seniorityBonus() ?? throw new \LogicException('No seniority clause.');
        // A bonus the company pays on its own (100,00) takes nothing off: an entitlement.
        $bonus = AgreementSeniority::of($clause, '280', new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($payDay), BigDecimal::of($hours), Money::euros('100.00'), $terms->minimumWage()?->baseValue);

        self::assertNotNull($bonus);
        self::assertSame([$years, $threshold, $amount], [$bonus->years, $bonus->threshold, (string) $bonus->due->toDecimal()]);
        self::assertFalse($bonus->isComplement());
    }

    /** @return iterable<string, array{string, int, bool}> unpaid hours of a 35-hour contract, whole calendar days entered, kept */
    public static function absences(): iterable
    {
        yield 'four days' => ['28', 4, true];
        yield 'a week, Monday to Sunday' => ['35', 7, true];
        yield 'six days taken apart' => ['42', 6, true];
        yield 'Monday to the next Monday: seven working days' => ['42', 8, false];
        yield 'eight days, no calendar days entered' => ['56', 0, false];
        yield 'an hour over six days' => ['43', 0, false];
    }

    #[DataProvider('absences')]
    public function testSixWorkingDaysOfUnpaidAbsenceAtMostKeepIt(string $hours, int $calendarDays, bool $kept): void
    {
        self::assertSame(6, $this->terms('2026-03-31')->seniorityBonus()?->unpaidDaysKept());
        self::assertSame($kept, AgreementSeniority::keepsThrough(6, BigDecimal::of($hours), BigDecimal::of('7'), $calendarDays));
    }

    /** @return iterable<string, array{int, ?string}> */
    public static function departures(): iterable
    {
        yield '4 years: none' => [4, null];
        yield '5 years' => [5, '1/2'];
        yield '6 years' => [6, '3/5'];
        yield '10 years' => [10, '1'];
        yield '25 years: 0,5 + 20 × 0,1' => [25, '5/2'];
        yield '40 years: no cap' => [40, '4'];
    }

    #[DataProvider('departures')]
    public function testTheMonthsOfAVoluntaryRetirement(int $years, ?string $months): void
    {
        $departure = AgreementSeverance::departureMonths($this->retirementClause(), $years);

        self::assertSame($months, null === $departure ? null : (string) $departure['months']);
    }

    public function testTheAmountOfAVoluntaryRetirement(): void
    {
        // 2 100,00 + 164,43 = 2 264,43; × 2,5 = 5 661,075.
        $departure = AgreementSeverance::departure($this->retirementClause(), '0787', 25, Money::euros('2264.43'));

        self::assertNotNull($departure);
        self::assertSame('5661.08', (string) $departure['amount']->toDecimal());
        self::assertStringContainsString('0,5 mois à partir de 5 ans, plus 0,1 mois par année complète au-delà', $departure['text']);
    }

    private function retirementClause(): RetirementIndemnityClause
    {
        return $this->terms('2026-09-30')->retirementIndemnity() ?? throw new \LogicException('No retirement clause.');
    }

    private function terms(string $day): AgreementTerms
    {
        return AgreementTerms::at(self::agreement('0787'), self::withAgreement($day, '0787'));
    }
}
