<?php

declare(strict_types=1);

namespace App\Tests\Service\Shared\Portal;

use App\Service\Shared\Portal\WorkingDays;
use PHPUnit\Framework\TestCase;

/** Deadlines carried to the next working day, on a calendar read by hand (review 3.9). */
final class WorkingDaysTest extends TestCase
{
    public function testEasterAndTheMovableHolidays(): void
    {
        // Easter Sunday: 5 April 2026, 28 March 2027, 20 April 2025.
        self::assertSame('2026-04-05', WorkingDays::easter(2026)->format('Y-m-d'));
        self::assertSame('2027-03-28', WorkingDays::easter(2027)->format('Y-m-d'));
        self::assertSame('2025-04-20', WorkingDays::easter(2025)->format('Y-m-d'));
        // 2026: Easter Monday 06/04, Ascension 14/05, Whit Monday 25/05.
        self::assertSame(['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25', '04-06', '05-14', '05-25'], WorkingDays::holidays(2026));
    }

    public function testADayOffIsCarriedToTheNextWorkingDay(): void
    {
        $carried = static fn (string $day): string => WorkingDays::carried(new \DateTimeImmutable($day))->format('Y-m-d');

        self::assertSame('2026-03-16', $carried('2026-03-15'), 'Sunday.');
        self::assertSame('2027-05-18', $carried('2027-05-15'), 'Saturday, then Whit Monday.');
        self::assertSame('2026-05-15', $carried('2026-05-14'), 'Ascension, a Thursday.');
        self::assertSame('2026-11-02', $carried('2026-11-01'), 'All Saints’ Day, a Sunday.');
        self::assertSame('2026-12-28', $carried('2026-12-25'), 'Christmas, a Friday, then the weekend.');
        self::assertSame('2026-06-15', $carried('2026-06-15'), 'A Monday stays.');
    }

    /** The delay of an event reported on the social portal (lot 13): five working days, the day after being the first. */
    public function testADelayCountsFromTheDayAfter(): void
    {
        $five = static fn (string $day): string => WorkingDays::after(new \DateTimeImmutable($day), 5)->format('Y-m-d');

        self::assertSame('2026-04-14', $five('2026-04-07'));
        self::assertSame('2026-10-07', $five('2026-09-30'));
        self::assertSame('2026-04-13', $five('2026-04-03'), 'Good Friday: the weekend and Easter Monday do not count.');
        self::assertSame('2026-06-05', $five('2026-05-30'), 'From a Saturday, the Monday is the first.');
        self::assertSame('2027-01-04', WorkingDays::after(new \DateTimeImmutable('2026-12-31'), 1)->format('Y-m-d'), 'New Year’s Day, then the weekend.');
    }
}
