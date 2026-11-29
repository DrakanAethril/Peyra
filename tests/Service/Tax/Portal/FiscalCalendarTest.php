<?php

declare(strict_types=1);

namespace App\Tests\Service\Tax\Portal;

use App\Enum\Tax\FiscalDeadlineState;
use App\Service\Tax\Portal\FiscalCalendar;
use App\Service\Tax\Vat\VatPeriod;
use PHPUnit\Framework\TestCase;

/** The fiscal calendar's deadlines and states, on dates written by hand (the CA3 due on the 19th of the next month). */
final class FiscalCalendarTest extends TestCase
{
    public function testADeadlineIsTheDayOfTheMonthAfterThePeriod(): void
    {
        self::assertSame('2026-03-19', FiscalCalendar::dueOn(new VatPeriod(new \DateTimeImmutable('2026-02-01'), new \DateTimeImmutable('2026-02-28')), 19)->format('Y-m-d'));
        // Sunday 19/04/2026 is carried to Monday 20/04, a quarter too.
        self::assertSame('2026-04-20', FiscalCalendar::dueOn(self::march(), 19)->format('Y-m-d'));
        self::assertSame('2026-04-20', FiscalCalendar::dueOn(new VatPeriod(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-03-31')), 19)->format('Y-m-d'), 'A quarter too.');
        self::assertSame('2027-01-19', FiscalCalendar::dueOn(new VatPeriod(new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31')), 19)->format('Y-m-d'));
        self::assertSame('2026-04-30', FiscalCalendar::dueOn(new VatPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31')), 31)->format('Y-m-d'), 'Never past the month’s end.');
        self::assertSame('2026-03-02', FiscalCalendar::dueOn(new VatPeriod(new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-01-31')), 31)->format('Y-m-d'), 'Saturday 28/02 carried to Monday 02/03.');
    }

    public function testTheStatesAtTheDossiersDate(): void
    {
        $due = new \DateTimeImmutable('2026-04-19');
        $state = static fn (string $today, ?string $filed = null, int $amount = 0, ?string $paid = null): FiscalDeadlineState => FiscalCalendar::state(self::march(), $due, null === $filed ? null : new \DateTimeImmutable($filed), $amount, null === $paid ? null : new \DateTimeImmutable($paid), new \DateTimeImmutable($today));

        self::assertSame(FiscalDeadlineState::Upcoming, $state('2026-03-31'));
        self::assertSame(FiscalDeadlineState::ToFile, $state('2026-04-11'));
        self::assertSame(FiscalDeadlineState::Near, $state('2026-04-12'), 'Seven days before.');
        self::assertSame(FiscalDeadlineState::Near, $state('2026-04-19'), 'The deadline itself.');
        self::assertSame(FiscalDeadlineState::Late, $state('2026-04-20'));
        self::assertSame(FiscalDeadlineState::ToPay, $state('2026-04-15', '2026-04-15', 3956));
        self::assertSame(FiscalDeadlineState::PaymentLate, $state('2026-04-20', '2026-04-15', 3956));
        self::assertSame(FiscalDeadlineState::Done, $state('2026-04-20', '2026-04-15', 3956, '2026-04-16'));
        self::assertSame(FiscalDeadlineState::Done, $state('2026-05-02', '2026-04-25', 0), 'A credit: nothing to pay, even filed late.');
        self::assertTrue(FiscalDeadlineState::Late->isAlert());
        self::assertFalse(FiscalDeadlineState::ToPay->isAlert());
    }

    private static function march(): VatPeriod
    {
        return new VatPeriod(new \DateTimeImmutable('2026-03-01'), new \DateTimeImmutable('2026-03-31'));
    }
}
