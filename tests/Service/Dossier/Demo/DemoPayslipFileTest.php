<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Enum\Payroll\AbsenceMethod;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Dossier\Demo\DemoPayslipFile;
use PHPUnit\Framework\TestCase;

/** The method a file of payslips values an absence at (step 9B.6b). */
final class DemoPayslipFileTest extends TestCase
{
    public function testAFileNamesItsAbsenceMethodOrKeepsTheOldOne(): void
    {
        self::assertSame(AbsenceMethod::RealHours, DemoPayslipFile::fromArray(['absence_method' => 'real_hours', 'months' => []], 'payslips.yaml')->absenceMethod);
        self::assertSame(AbsenceMethod::BEFORE_THE_CHOICE, DemoPayslipFile::fromArray(['months' => []], 'payslips.yaml')->absenceMethod);
    }

    public function testAnUnknownMethodIsRefused(): void
    {
        $this->expectExceptionMessage('payslips.yaml : absence_method');
        DemoPayslipFile::fromArray(['absence_method' => 'calendar', 'months' => []], 'payslips.yaml');
    }

    /** What the public holidays of the month were (step 9D.4), by day. */
    public function testThePublicHolidays(): void
    {
        $months = static fn (string $day, string $choice): array => ['months' => [['month' => '2026-07', 'elements' => ['H10' => ['public_holidays' => [$day => $choice]]]]]];
        self::assertSame(['2026-07-14' => PublicHolidayEntry::WorkedPaid], DemoPayslipFile::fromArray($months('2026-07-14', 'worked_paid'), 'payslips.yaml')->months[0]['elements']['H10']->publicHolidays);

        $this->expectExceptionMessage('public_holidays 2026-07-14');
        DemoPayslipFile::fromArray($months('2026-07-14', 'party'), 'payslips.yaml');
    }

    /** The leave of the period still running, taken early (step 9C.6); without `since`, that of the period closed. */
    public function testAPaidLeaveMaySayThePeriodStillRunning(): void
    {
        $leave = ['hours' => '35.00', 'days_taken' => '6', 'days_acquired' => '15', 'gross_before' => '0.00'];
        $elements = ['A06' => ['paid_leave' => $leave + ['since' => '2026-06-01']], 'A07' => ['paid_leave' => $leave]];
        $read = DemoPayslipFile::fromArray(['months' => [['month' => '2026-12', 'elements' => $elements]]], 'payslips.yaml')->months[0]['leave'];
        self::assertSame(['2026-06-01', null], [$read['A06']['since']?->format('Y-m-d'), $read['A07']['since']]);

        $this->expectExceptionMessage('payslips.yaml');
        $elements['A06']['paid_leave']['since'] = 'juin';
        DemoPayslipFile::fromArray(['months' => [['month' => '2026-12', 'elements' => $elements]]], 'payslips.yaml');
    }
}
