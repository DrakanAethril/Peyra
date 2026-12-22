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
use App\Service\Payroll\Agreement\SickPayProposal;
use App\Tests\Service\Payroll\Engine\AgreementFixture;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\TestCase;

/**
 * The days of an arrest under IDCC 787, art. 7.3 (step 9B.4; read again on 22/12/2026), against the law's: from one year of
 * seniority, the net from the 4th calendar day; an arrest gives thirty calendar days at most « y compris les délais de
 * carence » (27 paid), the arrests of a calendar year thirty days paid at most. The law (D1226-1 to D1226-4): seven days of
 * waiting, 30 days at 90 % and 30 at two thirds from one to six years of seniority, over twelve rolling months. Every date is
 * counted by hand.
 */
final class AgreementNetSickPayTest extends TestCase
{
    use AgreementFixture;
    use StandardPlanFixture;

    private const string HIRED = '2023-03-01';

    public function testT07InApril(): void
    {
        // Hired 01/02/2010, 07-24/04/2026: waiting on the 7th, 8th and 9th, the net from the 10th (15 days, 11 worked: 77 h).
        $proposal = $this->propose('2026-04-07', '2026-04-24', '2010-02-01');

        self::assertSame([['agreement', 1, '2026-04-10', '2026-04-24', 15]], $this->runs($proposal));
        $month = SickPayMonth::of($proposal, new \DateTimeImmutable('2026-04-01'), '151.67');
        self::assertSame(['77.00', '98.00', 14], [(string) $month->lines[0]['hours'], (string) $month->absenceHours, $month->absenceDays]);
    }

    public function testTheLawTakesOverAfterTheThirtiethDay(): void
    {
        // 07/04 to 25/05/2026: the 30th day is 06/05, 27 days paid; the law's 30 days at 90 % run from 14/04 to 13/05, its two
        // thirds from the 14th.
        self::assertSame([
            ['agreement', 1, '2026-04-10', '2026-05-06', 27],
            ['legal', 1, '2026-05-07', '2026-05-13', 7],
            ['legal', 2, '2026-05-14', '2026-05-25', 12],
        ], $this->runs($this->propose('2026-04-07', '2026-05-25')));
    }

    public function testTwoArrestsUseUpTheThirtyDaysOfTheYear(): void
    {
        // 05-24/01/2026: the agreement 08-24/01 (17 days), the law 12-24/01 (13). Then 02/03 to 05/04: 13 days left, 05-17/03;
        // the law's 17 days left at 90 % ran from 09/03 to 25/03, then two thirds.
        $past = [$this->past('2026-01-05', '2026-01-24', '2026-01-01')];
        $counters = $this->counters($past, '2026-03-02');
        self::assertSame([[13], [17]], [$counters->legal, $counters->agreement]);

        self::assertSame([
            ['agreement', 1, '2026-03-05', '2026-03-17', 13],
            ['legal', 1, '2026-03-18', '2026-03-25', 8],
            ['legal', 2, '2026-03-26', '2026-04-05', 11],
        ], $this->runs($this->propose('2026-03-02', '2026-04-05', self::HIRED, $counters)));

        // A third arrest of the year: the thirty days are spent, the law's second period alone from its 8th day.
        $past = [...$past, $this->past('2026-03-02', '2026-04-05', '2026-03-01'), $this->past('2026-03-02', '2026-04-05', '2026-04-01')];
        $counters = $this->counters($past, '2026-06-01');
        self::assertSame([[30, 11], [30]], [$counters->legal, $counters->agreement]);
        self::assertSame([['legal', 2, '2026-06-08', '2026-06-12', 5]], $this->runs($this->propose('2026-06-01', '2026-06-12', self::HIRED, $counters)));
    }

    public function testTheDaysCountTheSameWhenTheLawIsTheFloor(): void
    {
        // 07/04 to 22/05/2026, whose May pays the law's 78,52 for 04-06/05 (PayslipNetGuaranteeTest): these days stay the
        // agreement's, 27 of its thirty, and the law counts its own from its 8th day, 30 then 9 (14-22/05).
        $counters = $this->counters([$this->past('2026-04-07', '2026-05-22', '2026-04-01'), $this->past('2026-04-07', '2026-05-22', '2026-05-01')], '2026-07-01');
        self::assertSame([[30, 9], [27]], [$counters->legal, $counters->agreement]);
        self::assertSame([
            ['agreement', 1, '2026-07-04', '2026-07-06', 3],
            ['legal', 2, '2026-07-08', '2026-07-15', 8],
        ], $this->runs($this->propose('2026-07-01', '2026-07-15', self::HIRED, $counters)));
    }

    public function testTheCounterStartsAgainOnTheFirstOfJanuary(): void
    {
        // 01-25/12/2025: the agreement 04-25/12 (22 days), the law 08-25/12 (18). In January 2026 the law still counts
        // them, the agreement no longer.
        $counters = $this->counters([$this->past('2025-12-01', '2025-12-25', '2025-12-01')], '2026-01-05');
        self::assertSame([[18], []], [$counters->legal, $counters->agreement]);

        // 14/12/2025 to 20/01/2026, twenty days already paid in 2025: ten left, 17-26/12; nothing more until the 31st but
        // the law's 90 % (from the 21st); the year's thirty days from 01/01, up to the arrest's 30th day, 12/01.
        self::assertSame([
            ['agreement', 1, '2025-12-17', '2025-12-26', 10],
            ['legal', 1, '2025-12-27', '2025-12-31', 5],
            ['agreement', 1, '2026-01-01', '2026-01-12', 12],
            ['legal', 1, '2026-01-13', '2026-01-19', 7],
            ['legal', 2, '2026-01-20', '2026-01-20', 1],
        ], $this->runs($this->propose('2025-12-14', '2026-01-20', self::HIRED, new SickPayCounters([], [20]))));
    }

    public function testNothingUnderOneYear(): void
    {
        self::assertSame([], $this->runs($this->propose('2026-04-07', '2026-04-24', '2025-04-08')));
    }

    private function propose(string $first, string $last, string $hiredOn = self::HIRED, ?SickPayCounters $counters = null): SickPayProposal
    {
        return AgreementSickPay::propose($this->legal(), $this->clause(), 'employees', new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($first), new \DateTimeImmutable($last), $counters ?? SickPayCounters::none());
    }

    /** @param list<PastSickLeave> $past */
    private function counters(array $past, string $firstDay): SickPayCounters
    {
        return SickPayHistory::counters($past, new \DateTimeImmutable(self::HIRED), new \DateTimeImmutable($firstDay), 12, $this->clause()->rollingMonths, $this->clause()->isCalendarYear());
    }

    private function past(string $from, string $to, string $month): PastSickLeave
    {
        return new PastSickLeave(new \DateTimeImmutable($from), new \DateTimeImmutable($to), new \DateTimeImmutable($month), $this->legal(), $this->clause(), 'employees');
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string, 4: int}> */
    private function runs(SickPayProposal $proposal): array
    {
        return array_map(static fn ($run): array => [$run->right->origin->value, $run->right->period, $run->from->format('Y-m-d'), $run->to->format('Y-m-d'), $run->days], $proposal->runs());
    }

    private function legal(): LegalSickPayTerms
    {
        return LegalSickPayTerms::at(self::regulatoryOn('2026-04-30'));
    }

    private function clause(): SickPayClause
    {
        return AgreementTerms::at(self::agreement('0787'), self::withAgreement('2026-04-30', '0787'))->sickPay() ?? throw new \LogicException('787 has a sick pay clause.');
    }
}
