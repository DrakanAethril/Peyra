<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Agreement;

use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Regulatory\RegulatoryValue;
use App\Enum\Payroll\SickPayOrigin;
use App\Service\Payroll\Agreement\AgreementFile;
use App\Service\Payroll\Agreement\AgreementSickPay;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Payroll\Agreement\LegalSickPayTerms;
use App\Service\Payroll\Agreement\SickPayCounters;
use App\Service\Payroll\Agreement\SickPayProposal;
use App\Service\Payroll\Agreement\SickPayRun;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Tests\Service\Payroll\Engine\StandardPlanFixture;
use PHPUnit\Framework\TestCase;

/**
 * The employer's complement in sickness, day by day, under IDCC 3222 (step 9A.8; conception § 16.3). The law:
 * L1226-1 (one year of seniority), D1226-1 (30 days at 90 %, 30 at two thirds), D1226-2 (10 days more per whole
 * period of 5 years beyond the year, 90 at most), D1226-3 (beyond 7 days of absence), D1226-4 (twelve months),
 * read on code.travail.gouv.fr on 7 December 2026. The agreement: art. 35 (ouvriers, employés: from the 4th day,
 * 45 days at 100 % and 45 at 75 % from 1 to 5 years, 90 and 60 from 5 years, 150 days over twelve months),
 * 35 bis (TAM: the same without waiting) and 36 (cadres: 3 months at 100 % then 3 at 50 %, one month more each per
 * 5 years, 6 at most; a month is 30 days) of the text of 19 January 2017. Calendar days, but for the workers' waiting
 * (days usually worked, Monday to Friday, step 9A.16). Every date below is
 * counted by hand from the arrest's first day.
 */
final class AgreementSickPayTest extends TestCase
{
    use StandardPlanFixture;

    public function testDamienFournierUnderTheAgreementRatherThanTheLaw(): void
    {
        // Hired 11/10/2021: five years on 11/10/2026, so the band « 5 years and more » (90 days at 100 %).
        // Arrest 12 to 21/10: waiting on 12, 13, 14 (3 days), 100 % from the 15th; the law waits until the 18th
        // (7 days) and would pay 90 % on the 19th, 20th, 21st.
        $proposal = $this->propose('workers', '2021-10-11', '2026-10-12', '2026-10-21');

        self::assertSame(60, $proposal->seniorityMonths);
        self::assertSame([[30, 30], [90, 60]], [$proposal->legalPeriods, $proposal->agreementPeriods]);
        self::assertSame([['agreement', 1, '1', '2026-10-15', '2026-10-21', 7]], $this->runs($proposal));
        foreach (['2026-10-12', '2026-10-13', '2026-10-14'] as $waiting) {
            self::assertNull($this->day($proposal, $waiting)->retained, $waiting.' is a day of waiting.');
        }
        self::assertNull($this->day($proposal, '2026-10-18')->legal, 'The law waits seven days.');
        $nineteenth = $this->day($proposal, '2026-10-19');
        self::assertSame(['0.9', '1'], [(string) $nineteenth->legal?->rate->strippedOfTrailingZeros(), (string) $nineteenth->agreement?->rate->strippedOfTrailingZeros()]);
        self::assertSame(SickPayOrigin::Agreement, $nineteenth->retained?->origin);
        self::assertSame([[3, 0], [7, 0]], [$proposal->consumed(SickPayOrigin::Legal), $proposal->consumed(SickPayOrigin::Agreement)]);
    }

    public function testTheWorkersWaitingCountsTheDaysUsuallyWorked(): void
    {
        // Art. 35, « à partir du 4e jour habituellement travaillé » (Légifrance, read on 08/12/2026; the independent
        // check of step 9A.16): an arrest from Thursday 05/02/2026 waits on Thursday 5, Friday 6 and Monday 9 - the
        // weekend counts for nothing -, then 100 % from Tuesday 10 (seven years of seniority); the law waits seven
        // calendar days and pays 90 % from the 12th.
        $proposal = $this->propose('workers', '2019-04-01', '2026-02-05', '2026-02-13');

        self::assertSame([['agreement', 1, '1', '2026-02-10', '2026-02-13', 4]], $this->runs($proposal));
        foreach (['2026-02-07', '2026-02-08', '2026-02-09'] as $waiting) {
            self::assertNull($this->day($proposal, $waiting)->agreement, $waiting.' is still waiting.');
        }
        self::assertSame('2026-02-12', $this->firstLegalDay($proposal));
    }

    public function testAWorkerOfOneToFiveYears(): void
    {
        // Hired 01/03/2023: 2 years 10 months on 05/01/2026, band 1-5 years (45 days at 100 %, 45 at 75 %); the law
        // 30 days at 90 % (12/01 to 10/02) and 30 at two thirds (11/02 to 12/03). A hundred days, 05/01 to 14/04:
        // waiting 05 to 07/01, 100 % from 08/01 to 21/02 (45 days), 75 % from 22/02 to 07/04 (45 days: more than the
        // law's two thirds), nothing from 08/04 - both regimes are exhausted.
        $proposal = $this->propose('workers', '2023-03-01', '2026-01-05', '2026-04-14');

        self::assertSame([
            ['agreement', 1, '1', '2026-01-08', '2026-02-21', 45],
            ['agreement', 2, '0.75', '2026-02-22', '2026-04-07', 45],
        ], $this->runs($proposal));
        self::assertSame('2026-03-12', $this->lastLegalDay($proposal));
        self::assertNull($this->day($proposal, '2026-04-08')->retained);
        self::assertSame([[30, 30], [45, 45]], [$proposal->consumed(SickPayOrigin::Legal), $proposal->consumed(SickPayOrigin::Agreement)]);
    }

    public function testATamIsPaidFromTheFirstDay(): void
    {
        // TAM hired 01/06/2024 (1 year 9 months): no waiting in art. 35 bis, 100 % from 02/03/2026 to 11/03.
        $proposal = $this->propose('supervisors', '2024-06-01', '2026-03-02', '2026-03-11');

        self::assertSame([['agreement', 1, '1', '2026-03-02', '2026-03-11', 10]], $this->runs($proposal));
        self::assertSame('2026-03-09', $this->firstLegalDay($proposal), 'The law from the 8th day.');
    }

    public function testACadreOfTenToFifteenYears(): void
    {
        // Cadre hired 01/05/2014: 11 years 9 months on 02/02/2026, band 10-15 years: 5 months at 100 % (150 days,
        // 02/02 to 01/07), then 5 at 50 %. The law: 141 months, two whole periods of 5 years beyond the year, so
        // 30 + 2 × 10 = 50 days each - exhausted on its 107th day (19/05), long before the 50 % begins.
        $proposal = $this->propose('executives', '2014-05-01', '2026-02-02', '2026-07-06');

        self::assertSame([[50, 50], [150, 150]], [$proposal->legalPeriods, $proposal->agreementPeriods]);
        self::assertSame([
            ['agreement', 1, '1', '2026-02-02', '2026-07-01', 150],
            ['agreement', 2, '0.5', '2026-07-02', '2026-07-06', 5],
        ], $this->runs($proposal));
        self::assertSame('2026-05-19', $this->lastLegalDay($proposal));
    }

    public function testTheLawWinsTheDaysItPaysMoreThanTheAgreement(): void
    {
        // Cadre hired 02/01/1995: 31 years on 05/01/2026, band 15 years and more (180 days at 100 %, 180 at 50 %);
        // the law at its ceiling, 90 days at 90 % (12/01 to 11/04) then 90 at two thirds (12/04 to 10/07). From the
        // 181st day (04/07) the agreement pays 50 %, less than the law's two thirds until 10/07: the law is retained
        // seven days, then the agreement again.
        $proposal = $this->propose('executives', '1995-01-02', '2026-01-05', '2026-07-13');

        self::assertSame([90, 90], $proposal->legalPeriods);
        self::assertSame([
            ['agreement', 1, '1', '2026-01-05', '2026-07-03', 180],
            ['legal', 2, (string) $this->legal()->secondRate->strippedOfTrailingZeros(), '2026-07-04', '2026-07-10', 7],
            ['agreement', 2, '0.5', '2026-07-11', '2026-07-13', 3],
        ], $this->runs($proposal));
    }

    public function testCountersOverTwelveMonths(): void
    {
        // Worker of five years, arrest 12 to 21/10/2026, both regimes already exhausted (150 and 60 days): nothing.
        self::assertSame([], $this->runs($this->propose('workers', '2021-01-04', '2026-10-12', '2026-10-21', new SickPayCounters([30, 30], [90, 60]))));

        // The agreement's 150 days are used, not the law's: 90 % from the 8th day, the 19th to the 21st.
        self::assertSame(
            [['legal', 1, '0.9', '2026-10-19', '2026-10-21', 3]],
            $this->runs($this->propose('workers', '2021-01-04', '2026-10-12', '2026-10-21', new SickPayCounters([], [90, 60]))),
        );

        // 145 days of the agreement used: 5 left at 75 % after the waiting, 15 to 19/10; the law exhausted.
        self::assertSame(
            [['agreement', 2, '0.75', '2026-10-15', '2026-10-19', 5]],
            $this->runs($this->propose('workers', '2021-01-04', '2026-10-12', '2026-10-21', new SickPayCounters([30, 30], [90, 55]))),
        );
    }

    public function testNothingUnderOneYear(): void
    {
        // Hired 01/01/2026, ill from 01/06: five months, neither the law nor the agreement.
        $proposal = $this->propose('workers', '2026-01-01', '2026-06-01', '2026-06-10');

        self::assertSame([[], [], []], [$proposal->legalPeriods, $proposal->agreementPeriods, $this->runs($proposal)]);
    }

    public function testWithoutTheClauseTheLawAlone(): void
    {
        $proposal = AgreementSickPay::propose($this->legal(), null, null, new \DateTimeImmutable('2021-10-11'), new \DateTimeImmutable('2026-10-12'), new \DateTimeImmutable('2026-10-21'), SickPayCounters::none());

        self::assertSame([['legal', 1, '0.9', '2026-10-19', '2026-10-21', 3]], $this->runs($proposal));
        self::assertSame([], $proposal->agreementPeriods);
    }

    public function testTheLegalPeriods(): void
    {
        // D1226-2: 10 days per whole period of 5 years beyond the year required, 90 at most; the same in 2025.
        $legal = $this->legal();
        self::assertSame([30, 30, 40, 50, 90, 90], array_map($legal->periodDaysFor(...), [12, 71, 72, 132, 372, 600]));
        self::assertSame(['0.9', 12, 7], [(string) $legal->firstRate->strippedOfTrailingZeros(), $legal->seniorityMonths, $legal->waitingDays]);
        self::assertEquals($legal, LegalSickPayTerms::at(self::regulatoryOn('2025-06-30')));
    }

    private function propose(string $category, string $hiredOn, string $first, string $last, ?SickPayCounters $counters = null): SickPayProposal
    {
        return AgreementSickPay::propose($this->legal(), $this->clause($first), $category, new \DateTimeImmutable($hiredOn), new \DateTimeImmutable($first), new \DateTimeImmutable($last), $counters ?? SickPayCounters::none());
    }

    private function legal(): LegalSickPayTerms
    {
        return LegalSickPayTerms::at(self::regulatoryOn('2026-10-31'));
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: string, 4: string, 5: int}> */
    private function runs(SickPayProposal $proposal): array
    {
        return array_map(static fn (SickPayRun $run): array => [$run->right->origin->value, $run->right->period, (string) $run->right->rate->strippedOfTrailingZeros(), $run->from->format('Y-m-d'), $run->to->format('Y-m-d'), $run->days], $proposal->runs());
    }

    private function day(SickPayProposal $proposal, string $day): \App\Service\Payroll\Agreement\SickPayDay
    {
        foreach ($proposal->days as $candidate) {
            if ($candidate->day->format('Y-m-d') === $day) {
                return $candidate;
            }
        }
        throw new \LogicException($day.' is not a day of the arrest.');
    }

    private function firstLegalDay(SickPayProposal $proposal): ?string
    {
        foreach ($proposal->days as $day) {
            if (null !== $day->legal) {
                return $day->day->format('Y-m-d');
            }
        }

        return null;
    }

    private function lastLegalDay(SickPayProposal $proposal): ?string
    {
        $last = null;
        foreach ($proposal->days as $day) {
            if (null !== $day->legal) {
                $last = $day->day->format('Y-m-d');
            }
        }

        return $last;
    }

    private function clause(string $day): SickPayClause
    {
        $definition = AgreementFile::parse((string) file_get_contents(\dirname(__DIR__, 4).'/config/regulatory/conventions/idcc-3222.yaml'), 'idcc-3222.yaml');
        $now = new \DateTimeImmutable('2026-12-07 10:00');
        $date = new \DateTimeImmutable($day);
        $inForce = [];
        foreach ($definition->entries as $entry) {
            $value = $entry->entry;
            if ($value->effectiveFrom <= $date && (!isset($inForce[$value->key]) || $inForce[$value->key]->getEffectiveFrom() < $value->effectiveFrom)) {
                $inForce[$value->key] = RegulatoryValue::fromFile($value, (int) $value->effectiveFrom->format('Y'), $now);
            }
        }

        return AgreementTerms::at(CollectiveAgreement::fromDefinition($definition, $now), new RegulatorySnapshot($date, $inForce))->sickPay()
            ?? throw new \LogicException('The sick pay clause is in force from 19 January 2017.');
    }
}
