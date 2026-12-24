<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Payslip;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipEstablishment;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Payroll\Payslip\MealProposal;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The number of meals proposed for a month (step 9D.3; IDCC 1979, art. 35; rép. min. n° 12083 of 24 February 2026: two for a day of
 * more than five hours, one otherwise; none during paid leave and sickness). July 2026 has 23 weekdays, the 14th is a public
 * holiday: 22 days worked.
 */
final class MealProposalTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** @param array<int|string, string> $absences hours by rubrique */
    #[DataProvider('months')]
    public function testTheMealsOfAMonth(int $expected, string $hours, array $absences = [], ?string $leave = null, string $hiredOn = '2024-09-02', ?string $exitOn = null): void
    {
        self::assertSame($expected, $this->proposal($hours, $this->elements($absences, $leave), $hiredOn, $exitOn)->meals());
    }

    /** @return iterable<string, array{0: int, 1: string, 2?: array<int|string, string>, 3?: ?string, 4?: string, 5?: ?string}> the meals, the hours of the contract, the absences, the hours of paid leave, the dates of the contract */
    public static function months(): iterable
    {
        yield '39 hours: 22 days of 7,80 h' => [44, '169'];
        yield '35 hours: days of 7 h' => [44, '151.67'];
        yield 'a part time of 30 hours a week: days of 6 h' => [44, '130'];
        yield 'of 25 hours: days of five hours, a short one' => [22, '108.33'];
        yield 'of 24 hours: days of 4,80 h' => [22, '104'];
        yield 'a week of paid leave' => [34, '169', [], '39'];
        yield 'three days of sickness' => [38, '169', ['1210' => '23.4']];
        yield 'one day not paid' => [42, '169', ['1200' => '7.8']];
        yield 'leave and sickness together' => [28, '169', ['1210' => '23.4'], '39'];
        yield 'three hours off a day: 4,80 h left, one meal' => [43, '169', ['1200' => '3']];
        yield 'two hours off: 5,80 h left, both meals' => [44, '169', ['1200' => '2']];
        yield 'the whole month on leave' => [0, '169', [], '171.6'];
        yield 'more hours than the month has' => [0, '169', [], '190'];
        yield 'hired on the 16th: 12 days' => [24, '169', [], null, '2026-07-16'];
        yield 'gone on the 10th: 8 days' => [16, '169', [], null, '2024-09-02', '2026-07-10'];
    }

    /**
     * The meals of a public holiday worked (step 9D.4): the 14th worked makes 23 days, 46 meals, whatever its compensation; at rest or off,
     * the 22 others. 15 August 2026 is a Saturday, beyond the five days of the count: 21 days, 42 meals.
     */
    public function testAPublicHolidayWorkedGivesItsMeals(): void
    {
        $meals = fn (string $month, string $day, PublicHolidayEntry $entry): int => $this->proposal('169', new PayslipElements(publicHolidays: [$day => $entry]), month: $month)->meals();

        self::assertSame([46, 46, 46, 44], array_map(static fn (PublicHolidayEntry $entry): int => $meals('2026-07-31', '2026-07-14', $entry), [PublicHolidayEntry::Worked, PublicHolidayEntry::WorkedPaid, PublicHolidayEntry::WorkedRest, PublicHolidayEntry::Rest]));
        self::assertSame(42, $meals('2026-08-31', '2026-08-15', PublicHolidayEntry::WorkedPaid));
        // With a week of leave: 5 days fewer.
        self::assertSame(36, $this->proposal('169', new PayslipElements(paidLeave: new PaidLeave('39', '5', '25', Money::euros('25000.00')), publicHolidays: ['2026-07-14' => PublicHolidayEntry::WorkedPaid]))->meals());
    }

    public function testTheButtonsFillOneRubrique(): void
    {
        $elements = $this->elements(['1102' => '6', '1420' => '3'], null);
        $proposal = $this->proposal('169', $elements);

        self::assertSame(['1102' => '6', '1411' => '44'], $this->quantities($proposal->fill($elements, true)));
        self::assertSame(['1102' => '6', '1420' => '44'], $this->quantities($proposal->fill($elements, false)));
        // A month without a day worked empties both.
        $elements = $this->elements(['1411' => '44'], '171.6');
        self::assertSame([], $this->quantities($this->proposal('169', $elements)->fill($elements, true)));
    }

    /** A dossier that removed one of the two rubriques has no proposal. */
    public function testNoProposalWithoutTheRubriques(): void
    {
        self::assertNull($this->proposalOf('169', new PayslipElements(), without: '1420'));
        self::assertNull($this->proposalOf('169', new PayslipElements(), without: '1411'));
    }

    /** The « Contrôles » card: no meal is to check, never a fault. */
    public function testTheControl(): void
    {
        $text = function (array $entered): array {
            $employee = new PayslipEmployee('Salarié', false, ContractType::Permanent, '169', Money::euros('2047.55'), BigDecimal::of('3'), new \DateTimeImmutable('2024-09-02'));
            $regulatory = self::withAgreement('2026-07-31', '1979');

            return MealProposal::control('1979', PayslipCalculator::calculate(new PayslipInput($employee, $this->elements($entered, null)->toVariables(), $regulatory, self::demoPlan(true), new PayslipEstablishment('8.69', '2.1', null, '169'), agreement: AgreementTerms::at(self::agreement('1979'), $regulatory))));
        };

        self::assertSame(['found' => true, 'text' => 'Nourriture de la convention : 42 repas fournis et 2 repas indemnisés'], $text(['1411' => '42', '1420' => '2']));
        self::assertSame(['found' => true, 'text' => 'Nourriture de la convention : 1 repas fourni'], $text(['1411' => '1']));
        self::assertSame(['found' => false, 'text' => 'Nourriture : aucun repas sur le bulletin, alors que la convention (IDCC 1979) nourrit ou indemnise chaque salarié présent aux heures des repas'], $text([]));
    }

    /** @param array<int|string, string> $entered */
    private function elements(array $entered, ?string $leave): PayslipElements
    {
        return new PayslipElements(array_map(BigDecimal::of(...), $entered), paidLeave: null === $leave ? null : new PaidLeave($leave, '5', '25', Money::euros('25000.00')));
    }

    private function proposal(string $hours, PayslipElements $elements, string $hiredOn = '2024-09-02', ?string $exitOn = null, string $month = '2026-07-31'): MealProposal
    {
        return $this->proposalOf($hours, $elements, $hiredOn, $exitOn, month: $month) ?? throw new \LogicException('The plan has both rubriques.');
    }

    private function proposalOf(string $hours, PayslipElements $elements, string $hiredOn = '2024-09-02', ?string $exitOn = null, string $without = '', string $month = '2026-07-31'): ?MealProposal
    {
        $day = new \DateTimeImmutable($month);
        $clause = AgreementTerms::at(self::agreement('1979'), self::withAgreement('2026-07-31', '1979'))->mealBenefit() ?? throw new \LogicException('1979 has the clause.');
        $plan = array_values(array_filter(self::demoPlan(true), static fn (PayrollItemSpec $spec): bool => $without !== $spec->code));

        return MealProposal::of($clause, new PayslipMonth($day, new \DateTimeImmutable($hiredOn), null === $exitOn ? null : new \DateTimeImmutable($exitOn)), BigDecimal::of($hours), $elements, $plan);
    }

    /** @return array<int|string, string> */
    private function quantities(PayslipElements $elements): array
    {
        $quantities = array_map(strval(...), $elements->quantities);
        ksort($quantities);

        return $quantities;
    }
}
