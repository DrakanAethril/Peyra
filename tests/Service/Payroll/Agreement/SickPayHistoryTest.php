<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Service\Payroll\Agreement\AgreementSickPay;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\LegalSickPayTerms;
use App\Service\Payroll\Agreement\PastSickLeave;
use App\Service\Payroll\Agreement\SickPayCounters;
use App\Service\Payroll\Agreement\SickPayHistory;
use App\Service\Payroll\Agreement\SickPayMonth;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\TestCase;

/**
 * The counters replayed from the arrests of validated payslips, and a proposal turned into hours (step 9A.9a), under IDCC
 * 3222 art. 35 (workers, 1 to 5 years: from the 4th day, 45 days at 100 % then 45 at 75 %; twelve rolling months) and
 * the law (D1226-1 to D1226-4: seven days of waiting, 30 days at 90 % then 30 at two thirds; twelve months).
 */
final class SickPayHistoryTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    private const string HIRED = '2023-03-02';

    public function testFournierInOctoberInHours(): void
    {
        // 12-21/10/2026, five years on the 11th: 100 % from the 15th (Thu) to the 21st (Wed) - 7 days, 5 working, 35 h;
        // absent the 8 working days of the arrest, 56 h.
        $proposal = AgreementSickPay::propose($this->legal(), $this->clause(), 'workers', new \DateTimeImmutable('2021-10-11'), new \DateTimeImmutable('2026-10-12'), new \DateTimeImmutable('2026-10-21'), SickPayCounters::none());
        $month = SickPayMonth::of($proposal, new \DateTimeImmutable('2026-10-01'), '151.67');

        self::assertSame([['agreement', 1, '2026-10-15', '2026-10-21', 7, 5, '35.00']], $this->lines($month));
        self::assertSame([8, '56.00', '7.00'], [$month->absenceDays, (string) $month->absenceHours, (string) $month->dailyHours]);
    }

    public function testADayOfAPartTimeContract(): void
    {
        // 104 h a month: 104 × 12 ÷ 52 = 24,00 h a week, 4,80 h a day.
        self::assertSame(['7.00', '4.80'], [(string) SickPayMonth::dailyHours('151.67'), (string) SickPayMonth::dailyHours('104')]);
    }

    public function testAnArrestOverTwoMonthsIsCutAtTheMonth(): void
    {
        // 26/10-06/11/2026, the agreement waits the 26th to the 28th, then 100 %: October 29-31 (2 working days),
        // November 1-6 (5 working days); the law's 90 % never beats 100 %.
        $proposal = AgreementSickPay::propose($this->legal(), $this->clause(), 'workers', new \DateTimeImmutable(self::HIRED), new \DateTimeImmutable('2026-10-26'), new \DateTimeImmutable('2026-11-06'), SickPayCounters::none());

        self::assertSame([['agreement', 1, '2026-10-29', '2026-10-31', 3, 2, '14.00']], $this->lines(SickPayMonth::of($proposal, new \DateTimeImmutable('2026-10-01'), '151.67')));
        $november = SickPayMonth::of($proposal, new \DateTimeImmutable('2026-11-01'), '151.67');
        self::assertSame([['agreement', 1, '2026-11-01', '2026-11-06', 6, 5, '35.00']], $this->lines($november));
        self::assertSame('35.00', (string) $november->absenceHours);
    }

    public function testTheCountersOfAnArrestCarriedByTwoValidatedPayslips(): void
    {
        // 21/09-15/10/2026 on the September and October payslips: the agreement 24/09-15/10 (22 days at 100 %), the law
        // 28/09-15/10 (18 days at 90 %).
        $past = [$this->past('2026-09-21', '2026-10-15', '2026-09-01'), $this->past('2026-09-21', '2026-10-15', '2026-10-01')];
        self::assertSame([[18], [22]], $this->counters($past, '2026-11-02'));

        // October not validated: only the days September paid - the agreement 24-30/09 (7), the law 28-30/09 (3).
        self::assertSame([[3], [7]], $this->counters([$this->past('2026-09-21', '2026-09-30', '2026-09-01')], '2026-11-02'));
    }

    public function testEachPastArrestIsReplayedWithTheCountersBeforeIt(): void
    {
        // A, from Thursday 01/01 to 20/02/2026 (January and February): the agreement waits the days usually worked -
        // the 2nd, 5th and 6th (step 9A.16), the 1st a public holiday taken as a day off (review 9A.R1) -, then its 45
        // days at 100 % (07/01-20/02), nothing left for 75 %; the law 30 at 90 % (08/01-06/02) then 14 at two thirds.
        // B, from Wednesday 01/04 to 10/04/2026: the agreement's first period is spent, 75 % from Saturday the 4th
        // (7 days); the law's second period from the 8th (3 days).
        $past = [
            $this->past('2026-04-01', '2026-04-10', '2026-04-01'),
            $this->past('2026-01-01', '2026-02-20', '2026-02-01'),
            $this->past('2026-01-01', '2026-01-31', '2026-01-01'),
        ];

        self::assertSame([[30, 17], [45, 7]], $this->counters($past, '2026-06-01'));
    }

    public function testOnlyTheTwelveMonthsBeforeTheArrestCount(): void
    {
        // 01-20/10/2025: the agreement 04-20/10 (17 days), the law 08-20/10 (13); an arrest on 15/10/2026 sees the days
        // from 15/10/2025 only - 6 of each.
        $past = [$this->past('2025-10-01', '2025-10-20', '2025-10-01')];

        self::assertSame([[13], [17]], $this->counters($past, '2026-06-01'));
        self::assertSame([[6], [6]], $this->counters($past, '2026-10-15'));
        self::assertSame([[], []], $this->counters($past, '2026-11-01'));
        self::assertSame([[], []], $this->counters($past, '2025-10-01'), 'An arrest from the same first day is the arrest itself.');
    }

    /**
     * @param list<PastSickLeave> $past
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private function counters(array $past, string $firstDay): array
    {
        $counters = SickPayHistory::counters($past, new \DateTimeImmutable(self::HIRED), new \DateTimeImmutable($firstDay), 12, 12);

        return [$counters->legal, $counters->agreement];
    }

    private function past(string $from, string $to, string $month): PastSickLeave
    {
        return new PastSickLeave(new \DateTimeImmutable($from), new \DateTimeImmutable($to), new \DateTimeImmutable($month), $this->legal(), $this->clause(), 'workers');
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string, 4: int, 5: int, 6: string}> */
    private function lines(SickPayMonth $month): array
    {
        return array_map(static fn (array $line): array => [$line['right']->origin->value, $line['right']->period, $line['from']->format('Y-m-d'), $line['to']->format('Y-m-d'), $line['days'], $line['workingDays'], (string) $line['hours']], $month->lines);
    }

    private function legal(): LegalSickPayTerms
    {
        return LegalSickPayTerms::at(self::regulatoryOn('2026-10-31'));
    }

    private function clause(): SickPayClause
    {
        return AgreementTerms::at(self::agreement(), self::withAgreement('2026-10-31'))->sickPay() ?? throw new \LogicException('3222 has a sick pay clause.');
    }
}
