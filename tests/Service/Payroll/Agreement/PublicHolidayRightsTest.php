<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\PublicHolidayRights;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipMonth;
use App\Service\Payroll\Payslip\PublicHolidayCount;
use App\Service\Payroll\Payslip\PublicHolidayMonth;
use App\Service\Shared\Money;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guaranteed public holidays of IDCC 1979 (step 9D.4; avenant n° 6, art. 6; annexe II of avenant n° 2 for the share of a seasonal
 * contract): when the right opens, how many days, what each day allows, and the count of the year. 2026: 1 January (Thursday), 6 April,
 * 1, 8, 14 and 25 May, 14 July (Tuesday), 15 August (Saturday), 1 November (Sunday), 11 November and 25 December.
 */
final class PublicHolidayRightsTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    #[DataProvider('contracts')]
    public function testTheRight(string $opensOn, int $days, string $hiredOn, ?string $endsOn = null, ?int $seasonMonthsBefore = null): void
    {
        $rights = $this->rights($hiredOn, $endsOn, $seasonMonthsBefore);

        self::assertSame([$opensOn, $days], [$rights->opensOn->format('Y-m-d'), $rights->guaranteedDays]);
        self::assertFalse($rights->isOpen($rights->opensOn->modify('-1 day')));
        self::assertTrue($rights->isOpen($rights->opensOn));
    }

    /** @return iterable<string, array{0: string, 1: int, 2: string, 3?: ?string, 4?: ?int}> */
    public static function contracts(): iterable
    {
        yield 'a permanent contract: a year, six days, no share before it' => ['2026-09-01', 6, '2025-09-01'];
        yield 'a fixed-term one, not seasonal: the same' => ['2027-06-01', 6, '2026-06-01', '2026-09-30'];
        yield 'a first season of four months: 6 × 4/12' => ['2027-03-01', 2, '2026-06-01', '2026-09-30', 0];
        yield 'two months, after two seasons of four: 6 × 2/12, open after one month' => ['2026-08-01', 1, '2026-07-01', '2026-08-31', 8];
        yield 'nine months done before: open on the first day' => ['2026-06-01', 2, '2026-06-01', '2026-09-30', 12];
        yield 'five months: 2,5 rounded up' => ['2026-05-01', 3, '2026-05-01', '2026-09-30', 9];
        yield 'three months and a half: 1,75 rounded up' => ['2026-06-01', 2, '2026-06-01', '2026-09-15', 9];
        yield 'a year or more: never more than six' => ['2026-01-01', 6, '2026-01-01', '2027-02-28', 9];
    }

    /** @param list<string> $expected */
    #[DataProvider('choices')]
    public function testWhatADayAllows(string $day, array $expected, string $hiredOn = '2020-06-02'): void
    {
        self::assertSame($expected, array_map(static fn (PublicHolidayEntry $entry): string => $entry->value, $this->rights($hiredOn)->choices(new \DateTimeImmutable($day))));
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2?: string}> */
    public static function choices(): iterable
    {
        yield 'the right open: worked is compensated, a day of rest may be' => ['2026-07-14', ['off', 'worked_paid', 'worked_rest', 'rest', 'rest_paid', 'rest_rest']];
        yield 'the right not open' => ['2026-07-14', ['off', 'worked', 'rest'], '2025-09-01'];
        yield '1 May: paid when worked, nothing on a day of rest' => ['2026-05-01', ['off', 'worked_paid', 'rest']];
        yield '1 May, without seniority' => ['2026-05-01', ['off', 'worked_paid', 'rest'], '2026-04-01'];
    }

    public function testAMinorApprenticeIsPaidAndNeverGivenRest(): void
    {
        $rights = $this->of(new PayslipEmployee('Apprenti', false, ContractType::Apprenticeship, '151.67', Money::euros('653.46'), BigDecimal::zero(), new \DateTimeImmutable('2025-09-01'), bornOn: new \DateTimeImmutable('2009-02-02')));

        self::assertSame([PublicHolidayEntry::DayOff, PublicHolidayEntry::WorkedPaid, PublicHolidayEntry::Rest], $rights->choices(new \DateTimeImmutable('2026-07-14')));
        // Eighteen, and a year of seniority: the rule of the others.
        self::assertContains(PublicHolidayEntry::WorkedRest, $rights->choices(new \DateTimeImmutable('2027-05-06')));
    }

    /** 3222 and 1486 pay a premium, 787 has no such clause: none has rights. */
    public function testNoRightsWithoutGuaranteedDays(): void
    {
        foreach (['3222', '0787', '1486'] as $idcc) {
            self::assertNull(PublicHolidayRights::of(AgreementTerms::at(self::agreement($idcc), self::withAgreement('2026-07-31', $idcc))->publicHolidays(), $this->employee('2020-06-02')), $idcc);
        }
    }

    public function testTheHolidaysOfAMonth(): void
    {
        $rights = $this->rights('2020-06-02');
        $may = PublicHolidayMonth::of($rights, new PayslipMonth(new \DateTimeImmutable('2026-05-31'), new \DateTimeImmutable('2020-06-02')));
        self::assertNotNull($may);
        self::assertSame(['2026-05-01', '2026-05-08', '2026-05-14', '2026-05-25'], array_keys($may->days));
        self::assertNull(PublicHolidayMonth::of($rights, new PayslipMonth(new \DateTimeImmutable('2026-06-30'), new \DateTimeImmutable('2020-06-02'))));
        // Only those of the contract.
        self::assertSame(['2026-05-25'], array_keys(PublicHolidayMonth::of($rights, new PayslipMonth(new \DateTimeImmutable('2026-05-31'), new \DateTimeImmutable('2026-05-20')))->days ?? []));

        // The usual is not kept; an empty value is the usual.
        $errors = [];
        self::assertSame(['2026-05-14' => PublicHolidayEntry::WorkedRest], $may->read(['publicHolidays.2026-05-01' => 'off', 'publicHolidays.2026-05-08' => '', 'publicHolidays.2026-05-14' => 'worked_rest'], $errors));
        self::assertSame([], $errors);
        $may->read(['publicHolidays.2026-05-01' => 'worked_rest', 'publicHolidays.2026-05-08' => 'party'], $errors);
        self::assertSame(['publicHolidays.2026-05-01' => 'Un choix de la liste.', 'publicHolidays.2026-05-08' => 'Un choix de la liste.'], $errors);
        self::assertSame(['publicHolidays.2026-05-01' => 'off', 'publicHolidays.2026-05-08' => 'off', 'publicHolidays.2026-05-14' => 'worked_paid', 'publicHolidays.2026-05-25' => 'off'], $may->typed(['2026-05-14' => PublicHolidayEntry::WorkedPaid]));

        $errors = [];
        $before = PublicHolidayMonth::of($this->rights('2025-09-01'), new PayslipMonth(new \DateTimeImmutable('2026-07-31'), new \DateTimeImmutable('2025-09-01')));
        $before?->read(['publicHolidays.2026-07-14' => 'worked_paid'], $errors);
        self::assertStringStartsWith('Aucune compensation n’est due ce jour-là', $errors['publicHolidays.2026-07-14'] ?? '');
    }

    /**
     * January to August: 1 January, Easter Monday, 8 and 25 May off; Ascension worked, given back as rest; 14 July worked, paid;
     * 15 August, a Saturday, a day of rest that gives nothing. Six days granted of six; 1 May is besides them.
     */
    public function testTheCountOfTheYear(): void
    {
        $entries = ['2026-05-01' => PublicHolidayEntry::WorkedPaid, '2026-05-14' => PublicHolidayEntry::WorkedRest, '2026-07-14' => PublicHolidayEntry::WorkedPaid];
        $count = $this->granted('2020-06-02', $entries, 8);
        self::assertSame([4, 1, 1, 6, 0], [$count->off, $count->paid, $count->rest, $count->granted(), $count->remaining()]);

        // Up to June, without July: five of six.
        self::assertSame(1, $this->granted('2020-06-02', $entries, 6)->remaining());

        // Hired on 2 June 2025, the right opens on 2 June 2026: only the holidays since then count, against the whole six - the text
        // says nothing of a first year begun.
        $first = $this->granted('2025-06-02', $entries, 8);
        self::assertSame([0, 1, 0, 5], [$first->off, $first->paid, $first->rest, $first->remaining()]);
    }

    /** @param array<string, PublicHolidayEntry> $entries */
    private function granted(string $hiredOn, array $entries, int $months): PublicHolidayCount
    {
        $rights = $this->rights($hiredOn);
        $payslips = [];
        for ($month = 1; $month <= $months; ++$month) {
            $payslips[] = ['month' => PublicHolidayMonth::of($rights, new PayslipMonth(new \DateTimeImmutable(\sprintf('2026-%02d-01', $month)), new \DateTimeImmutable($hiredOn))), 'entries' => $entries];
        }

        return PublicHolidayCount::of($rights, $payslips);
    }

    private function rights(string $hiredOn, ?string $endsOn = null, ?int $seasonMonthsBefore = null): PublicHolidayRights
    {
        return $this->of($this->employee($hiredOn, $endsOn, $seasonMonthsBefore));
    }

    private function of(PayslipEmployee $employee): PublicHolidayRights
    {
        return PublicHolidayRights::of(AgreementTerms::at(self::agreement('1979'), self::withAgreement('2026-07-31', '1979'))->publicHolidays(), $employee) ?? throw new \LogicException('1979 guarantees days.');
    }

    private function employee(string $hiredOn, ?string $endsOn = null, ?int $seasonMonthsBefore = null): PayslipEmployee
    {
        return new PayslipEmployee('Salarié', false, null === $endsOn ? ContractType::Permanent : ContractType::FixedTerm, '169', Money::euros('2047.55'), BigDecimal::zero(), new \DateTimeImmutable($hiredOn), contractEndsOn: null === $endsOn ? null : new \DateTimeImmutable($endsOn), seasonMonthsBefore: $seasonMonthsBefore);
    }
}
