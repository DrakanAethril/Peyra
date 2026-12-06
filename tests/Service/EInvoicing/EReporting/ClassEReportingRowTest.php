<?php

declare(strict_types=1);

namespace App\Tests\Service\EInvoicing\EReporting;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Service\Dossier\ClassDossierRow;
use App\Service\EInvoicing\EReporting\ClassEReportingRow;
use App\Service\EInvoicing\EReporting\EReportingContent;
use App\Service\EInvoicing\EReporting\EReportingFrequency;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\EInvoicing\EReporting\EReportingPeriods;
use PHPUnit\Framework\TestCase;

/**
 * Classe › Déclarations' e-reporting column (step 6.3i): what a dossier's two calendars count - periods due,
 * transmitted (and past their deadline), late, rejected.
 */
final class ClassEReportingRowTest extends TestCase
{
    public function testTheCalendarsAreCounted(): void
    {
        $dossier = $this->createStub(Dossier::class);
        $row = new ClassDossierRow($dossier, [], null, null, false);
        $decade = new EReportingFrequency(EReportingFrequency::DECADE, [20, 30, 10]);
        $month = new EReportingFrequency(EReportingFrequency::MONTH, [10]);
        $late = $this->filing($dossier, 'ER-2026-000002', '2026-11-01', '2026-11-25', '2026-11-20');
        $onTime = $this->filing($dossier, 'ER-2026-000003', '2026-11-11', '2026-11-27', '2026-11-30');

        $counted = ClassEReportingRow::of($row, new \DateTimeImmutable('2026-09-01'), [
            [
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-21'), $decade), EReportingPeriodState::Upcoming),
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-11'), $decade), EReportingPeriodState::Filed, $onTime),
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-01'), $decade), EReportingPeriodState::Filed, $late, 1),
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-10-21'), $decade), EReportingPeriodState::Late),
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-10-11'), $decade), EReportingPeriodState::Empty),
            ],
            [
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-11-01'), $month), EReportingPeriodState::Upcoming),
                self::line(EReportingPeriods::containing(new \DateTimeImmutable('2026-10-01'), $month), EReportingPeriodState::ToFile, null, 2),
            ],
        ]);

        self::assertSame([4, 2, 1, 1, 3], [$counted->due, $counted->filed, $counted->filedLate, $counted->late, $counted->rejected]);
        self::assertSame(['ER-2026-000003', 'ER-2026-000002'], array_map(static fn (EReportingFiling $filing): string => $filing->getNumber(), $counted->deposited));
    }

    /** @return array{period: EReportingPeriod, state: EReportingPeriodState, deposited: ?EReportingFiling, rejected: int} */
    private static function line(EReportingPeriod $period, EReportingPeriodState $state, ?EReportingFiling $deposited = null, int $rejected = 0): array
    {
        return ['period' => $period, 'state' => $state, 'deposited' => $deposited, 'rejected' => $rejected];
    }

    private function filing(Dossier $dossier, string $number, string $start, string $filedOn, string $dueOn): EReportingFiling
    {
        return new EReportingFiling($dossier, EReportingKind::Transactions, new \DateTimeImmutable($start), new \DateTimeImmutable($start), $number, new EReportingContent('552100554', false, [], []), new \DateTimeImmutable($filedOn), new \DateTimeImmutable($dueOn), [], null);
    }
}
