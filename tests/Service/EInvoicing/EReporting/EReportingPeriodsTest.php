<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Enum\EInvoicing\EReportingPeriodState;
use App\Service\EInvoicing\EReporting\EReportingFrequency;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\EInvoicing\EReporting\EReportingPeriods;
use PHPUnit\Framework\TestCase;

/**
 * The periods of the e-reporting of transactions and their deadlines (step 6.3h): by decade at the réel normal
 * monthly, by month at the réel normal quarterly, by civil bimester under the franchise, each deadline carried
 * to a working day.
 */
final class EReportingPeriodsTest extends TestCase
{
    public function testDecadesOfTheRealNormalMonthly(): void
    {
        $decade = self::decade();

        self::assertSame(['2026-11-01', '2026-11-10', '2026-11-20', '1re décade de novembre 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-10'), $decade)));
        self::assertSame(['2026-11-11', '2026-11-20', '2026-11-30', '2e décade de novembre 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-18'), $decade)));
        self::assertSame(['2026-11-21', '2026-11-30', '2026-12-10', '3e décade de novembre 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-30'), $decade)));
    }

    public function testFebruarysSecondDecadeFallsDueOnItsLastDayCarriedToAWorkingDay(): void
    {
        // 28/02/2026 is a Saturday: Monday 02/03.
        self::assertSame(['2026-02-11', '2026-02-20', '2026-03-02', '2e décade de février 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-02-15'), self::decade())));
        // 29/02/2028 is a Tuesday.
        self::assertSame('2028-02-29', EReportingPeriods::containing(new \DateTimeImmutable('2028-02-12'), self::decade())->dueOn->format('Y-m-d'));
        // The third decade of February runs to its last day.
        self::assertSame('2026-02-28', EReportingPeriods::containing(new \DateTimeImmutable('2026-02-21'), self::decade())->end->format('Y-m-d'));
    }

    public function testADeadlineOnAPublicHolidayIsCarried(): void
    {
        // 20/04/2025 is Easter Sunday, 21/04 Easter Monday: Tuesday 22/04.
        self::assertSame('2025-04-22', EReportingPeriods::containing(new \DateTimeImmutable('2025-04-05'), self::decade())->dueOn->format('Y-m-d'));
        // 30/05/2030 is Ascension Thursday.
        self::assertSame('2030-05-31', EReportingPeriods::containing(new \DateTimeImmutable('2030-05-15'), self::decade())->dueOn->format('Y-m-d'));
    }

    public function testMonthsOfTheRealNormalQuarterly(): void
    {
        $month = new EReportingFrequency(EReportingFrequency::MONTH, [10]);

        self::assertSame(['2026-09-01', '2026-09-30', '2026-10-12', 'septembre 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-09-08'), $month)));
        self::assertSame(['2026-12-01', '2026-12-31', '2027-01-11', 'décembre 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-12-31'), $month)));
    }

    public function testCivilBimestersOfTheFranchise(): void
    {
        $bimester = new EReportingFrequency(EReportingFrequency::BIMESTER, [30]);

        self::assertSame(['2026-01-01', '2026-02-28', '2026-03-30', 'janvier-février 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-02-14'), $bimester)));
        self::assertSame(['2026-11-01', '2026-12-31', '2027-02-01', 'novembre-décembre 2026'], self::describe(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-03'), $bimester)));
    }

    public function testBetweenListsEveryPeriodOldestFirst(): void
    {
        $periods = EReportingPeriods::between(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2026-10-05'), self::decade());

        self::assertSame(['2026-09-01', '2026-09-11', '2026-09-21', '2026-10-01'], array_map(static fn (EReportingPeriod $period): string => $period->key(), $periods));
    }

    public function testWhereAPeriodStands(): void
    {
        $period = EReportingPeriods::containing(new \DateTimeImmutable('2026-11-05'), self::decade());

        self::assertSame(EReportingPeriodState::Upcoming, EReportingPeriods::state($period, new \DateTimeImmutable('2026-11-10'), true, false));
        self::assertSame(EReportingPeriodState::ToFile, EReportingPeriods::state($period, new \DateTimeImmutable('2026-11-11'), true, false));
        self::assertSame(EReportingPeriodState::ToFile, EReportingPeriods::state($period, new \DateTimeImmutable('2026-11-20'), true, false));
        self::assertSame(EReportingPeriodState::Late, EReportingPeriods::state($period, new \DateTimeImmutable('2026-11-21'), true, false));
        self::assertSame(EReportingPeriodState::Empty, EReportingPeriods::state($period, new \DateTimeImmutable('2026-11-21'), false, false));
        self::assertSame(EReportingPeriodState::Filed, EReportingPeriods::state($period, new \DateTimeImmutable('2026-11-21'), true, true));
    }

    private static function decade(): EReportingFrequency
    {
        return new EReportingFrequency(EReportingFrequency::DECADE, [20, 30, 10]);
    }

    /** @return array{string, string, string, string} */
    private static function describe(EReportingPeriod $period): array
    {
        return [$period->start->format('Y-m-d'), $period->end->format('Y-m-d'), $period->dueOn->format('Y-m-d'), $period->label()];
    }
}
