<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Enum\Payroll\SickLeaveNature;
use App\Service\Payroll\Agreement\AgreementSickPay;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\LegalSickPayTerms;
use App\Service\Payroll\Agreement\PastSickLeave;
use App\Service\Payroll\Agreement\SickPayCounters;
use App\Service\Payroll\Agreement\SickPayHistory;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The days of an arrest under IDCC 2216 (step 9E.6; art. 7.4 and article 3 of annexes I to III, read on 24/12/2026), against the
 * law's: seven calendar days of waiting for employees and supervisors, none for executives, lifted by a stay in hospital, an arrest of
 * more than two months or a work accident; one month of seniority and more days for a work accident. Every date is counted by hand.
 */
final class Agreement2216SickPayTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    /** @param list<array{0: string, 1: int, 2: string, 3: string, 4: int}> $expected */
    #[DataProvider('arrests')]
    public function testAnArrest(string $category, string $hiredOn, string $first, string $last, SickLeaveNature $nature, array $expected): void
    {
        self::assertSame($expected, $this->runs($category, $hiredOn, $first, $last, $nature));
    }

    /** @return iterable<string, array{string, string, string, string, SickLeaveNature, list<array{0: string, 1: int, 2: string, 3: string, 4: int}>}> */
    public static function arrests(): iterable
    {
        // From one to five years: 30 days at 100 %, 15 at 90 % (the law: 30 at 90 %, 30 at two thirds, from the 8th day).
        yield 'an illness waits seven days' => ['employees', '2024-03-01', '2026-04-13', '2026-06-05', SickLeaveNature::Illness, [
            ['agreement', 1, '2026-04-20', '2026-05-19', 30],
            ['agreement', 2, '2026-05-20', '2026-06-03', 15],
            ['legal', 2, '2026-06-04', '2026-06-05', 2],
        ]];
        // The law still waits: its 90 % of the gross runs from 20/04 to 19/05, on a par with the clause's 90 % of the net from 13/05.
        yield 'a stay in hospital does not' => ['employees', '2024-03-01', '2026-04-13', '2026-06-05', SickLeaveNature::Hospitalisation, [
            ['agreement', 1, '2026-04-13', '2026-05-12', 30],
            ['legal', 1, '2026-05-13', '2026-05-19', 7],
            ['agreement', 2, '2026-05-20', '2026-05-27', 8],
            ['legal', 2, '2026-05-28', '2026-06-05', 9],
        ]];
        // Two months to the day (12/06), then one day more.
        yield 'two months wait' => ['supervisors', '2024-03-01', '2026-04-13', '2026-06-12', SickLeaveNature::Illness, [
            ['agreement', 1, '2026-04-20', '2026-06-12', 54],
        ]];
        yield 'more than two months do not' => ['supervisors', '2024-03-01', '2026-04-13', '2026-06-13', SickLeaveNature::Illness, [
            ['agreement', 1, '2026-04-13', '2026-06-06', 55],
            ['legal', 2, '2026-06-07', '2026-06-13', 7],
        ]];
        yield 'an executive never waits' => ['executives', '2024-03-01', '2026-04-13', '2026-04-24', SickLeaveNature::Illness, [
            ['agreement', 1, '2026-04-13', '2026-04-24', 12],
        ]];
        // The law's own waiting days fall too (D1226-3): 30 days at 90 % from the first, behind the clause's 100 %.
        yield 'a work accident' => ['employees', '2024-03-01', '2026-04-13', '2026-06-05', SickLeaveNature::WorkAccident, [
            ['agreement', 1, '2026-04-13', '2026-05-12', 30],
            ['agreement', 2, '2026-05-13', '2026-05-27', 15],
            ['legal', 2, '2026-05-28', '2026-06-05', 9],
        ]];
        // From 10 to 15 years: 90 days for an illness, 30 more for a work accident.
        yield 'a work accident adds a supervisor days' => ['supervisors', '2015-03-02', '2026-01-05', '2026-05-15', SickLeaveNature::WorkAccident, [
            ['agreement', 1, '2026-01-05', '2026-05-04', 120],
        ]];
        yield 'one month is enough for a work accident' => ['employees', '2026-03-02', '2026-04-13', '2026-04-24', SickLeaveNature::WorkAccident, [
            ['agreement', 1, '2026-04-13', '2026-04-24', 12],
        ]];
        yield 'less than one month is not' => ['employees', '2026-03-20', '2026-04-13', '2026-04-24', SickLeaveNature::WorkAccident, []];
        yield 'an illness under a year' => ['executives', '2025-04-14', '2026-04-13', '2026-04-24', SickLeaveNature::Illness, []];
    }

    /** The twelve months before: a work accident is counted again as one, from its first day. */
    public function testAPastWorkAccidentCounts(): void
    {
        $past = new PastSickLeave(new \DateTimeImmutable('2026-01-05'), new \DateTimeImmutable('2026-01-16'), new \DateTimeImmutable('2026-01-01'), $this->legal(), $this->clause(), 'employees', SickLeaveNature::WorkAccident);
        $counters = SickPayHistory::counters([$past], new \DateTimeImmutable('2024-03-01'), new \DateTimeImmutable('2026-04-13'), 12, 12);
        self::assertSame([[12], [12]], [$counters->legal, $counters->agreement]);

        // 18 days left at 100 %, the 15 at 90 % next; the law's 18 days left at 90 % ran along with the first ones.
        self::assertSame([
            ['agreement', 1, '2026-04-20', '2026-05-07', 18],
            ['agreement', 2, '2026-05-08', '2026-05-10', 3],
        ], $this->runs('employees', '2024-03-01', '2026-04-13', '2026-05-10', SickLeaveNature::Illness, $counters));
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string, 4: int}> */
    private function runs(string $category, string $hiredOn, string $first, string $last, SickLeaveNature $nature, ?SickPayCounters $counters = null): array
    {
        $proposal = AgreementSickPay::propose($this->legal(), $this->clause(), $category, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($first), new \DateTimeImmutable($last), $counters ?? SickPayCounters::none(), $nature);

        return array_map(static fn ($run): array => [$run->right->origin->value, $run->right->period, $run->from->format('Y-m-d'), $run->to->format('Y-m-d'), $run->days], $proposal->runs());
    }

    private function legal(): LegalSickPayTerms
    {
        return LegalSickPayTerms::at(self::regulatoryOn('2026-04-30'));
    }

    private function clause(): SickPayClause
    {
        return AgreementTerms::at(self::agreement('2216'), self::withAgreement('2026-04-30', '2216'))->sickPay() ?? throw new \LogicException('2216 has a sick pay clause.');
    }
}
