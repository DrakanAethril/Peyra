<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\Clause\PublicHolidaysClause;
use App\Service\Payroll\Engine\PayslipEmployee;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What the guaranteed public holidays of an agreement (1979, avenant n° 6, art. 6) give an employee, pure:
 * - the right opens after a year of seniority, nothing before it, not even a share; under a seasonal contract, after nine months, the
 *   earlier seasonal contracts in the company counted (L1244-2). It is read on the day of the holiday;
 * - from then on a holiday worked is compensated by a day, paid or of rest; one falling on a day of rest is so too when it is one of
 *   the guaranteed days, and gives nothing as one of the others - which of the two it is, whoever enters the payslip says;
 * - the number guaranteed a year: six, or for a seasonal contract its months out of twelve, rounded up (annexe II: 4/12 of the days);
 * - whatever the seniority: 1 May worked is paid twice (L3133-6; art. 26.1), and so is any holiday an apprentice under 18 works
 *   (avenant n° 2, art. 11.3). Both are pay: no rest replaces them.
 */
final readonly class PublicHolidayRights
{
    private const string MAY_FIRST = '05-01';
    private const int MAJORITY = 18;

    private function __construct(
        /** The first day of the right. */
        public \DateTimeImmutable $opensOn,
        /** The days guaranteed in a year. */
        public int $guaranteedDays,
        private ?\DateTimeImmutable $minorUntil,
    ) {
    }

    /** Null for a clause without guaranteed days (3222, 1486), or without a day of hire to count from. */
    public static function of(?PublicHolidaysClause $clause, PayslipEmployee $employee): ?self
    {
        if (null === $clause?->guaranteed || null === $employee->hiredOn) {
            return null;
        }
        $terms = $clause->guaranteed;
        $before = $employee->seasonMonthsBefore;
        $months = null === $before ? $terms['seniorityMonths'] : max(0, $terms['seasonalSeniorityMonths'] - $before);

        return new self(
            $employee->hiredOn->modify(\sprintf('+%d months', $months)),
            null === $before || null === $employee->contractEndsOn ? $terms['days'] : self::prorated($terms['days'], $employee->hiredOn, $employee->contractEndsOn),
            $employee->isApprentice() ? $employee->bornOn?->modify(\sprintf('+%d years', self::MAJORITY)) : null,
        );
    }

    /** 1 May has its own rule: it is besides the guaranteed days and the others. */
    public static function isMayFirst(\DateTimeImmutable $day): bool
    {
        return self::MAY_FIRST === $day->format('m-d');
    }

    /** What a holiday nobody said anything of was: a day off with pay from Monday to Friday, a day of rest at the weekend. */
    public static function defaultOf(\DateTimeImmutable $day): PublicHolidayEntry
    {
        return (int) $day->format('N') < 6 ? PublicHolidayEntry::DayOff : PublicHolidayEntry::Rest;
    }

    public function isOpen(\DateTimeImmutable $day): bool
    {
        return $day >= $this->opensOn;
    }

    public function isMinorApprentice(\DateTimeImmutable $day): bool
    {
        return null !== $this->minorUntil && $day < $this->minorUntil;
    }

    /** @return list<PublicHolidayEntry> what the day may have been, its compensation included */
    public function choices(\DateTimeImmutable $day): array
    {
        $open = $this->isOpen($day) && !self::isMayFirst($day);
        $worked = match (true) {
            self::isMayFirst($day), $this->isMinorApprentice($day) => [PublicHolidayEntry::WorkedPaid],
            $open => [PublicHolidayEntry::WorkedPaid, PublicHolidayEntry::WorkedRest],
            default => [PublicHolidayEntry::Worked],
        };

        return [PublicHolidayEntry::DayOff, ...$worked, PublicHolidayEntry::Rest, ...($open ? [PublicHolidayEntry::RestPaid, PublicHolidayEntry::RestRest] : [])];
    }

    /** Why the day is paid, for the explanation of the line. */
    public function reason(\DateTimeImmutable $day, PublicHolidayEntry $entry): string
    {
        return match (true) {
            self::isMayFirst($day) => 'travaillé, indemnité égale au salaire de la journée (article L3133-6 du code du travail)',
            $this->isMinorApprentice($day) && $entry->isWorked() => 'travaillé par un apprenti mineur, salaire de la journée doublé (avenant n° 2, art. 11.3)',
            $entry->isWorked() => 'travaillé, compensé par une journée payée (avenant n° 6, art. 6)',
            default => 'jour garanti tombé un jour de repos, indemnisé (avenant n° 6, art. 6)',
        };
    }

    /** The days for the months of the contract out of twelve, rounded up; the days beyond the whole months in thirtieths. */
    private static function prorated(int $days, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $length = $from->diff($to->modify('+1 day'));
        $thirtieths = min(360, ($length->y * 12 + $length->m) * 30 + min(30, $length->d));

        return BigDecimal::of($days)->multipliedBy($thirtieths)->dividedBy(360, 0, RoundingMode::Up)->toInt();
    }
}
