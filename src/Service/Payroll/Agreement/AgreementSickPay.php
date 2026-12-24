<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\SickLeaveNature;
use App\Enum\Payroll\SickPayOrigin;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;

/**
 * The employer's complement in sickness, day by day (conception § 16.3, step 9A.8). Two regimes run side by side
 * over the calendar days of one arrest - the law's (L1226-1, D1226-1 to D1226-4) and the agreement's clause
 * `sick_pay` for the employee's category - each with its own waiting days counted from the arrest's first day, its
 * seniority read on that first day (whole months from the hire), its periods and its counters; **the higher rate
 * of the day is retained**, the law on a tie. Days are calendar days; the law's waiting days too (D1226-3), a clause's
 * unless it counts them in days usually worked - Monday to Friday less the public holidays, all taken as days off, as
 * SickPayMonth reads them (3222's workers: « à partir du 4e jour habituellement travaillé », found by the independent
 * check of step 9A.16; the holidays left out at review 9A.R1, with the month's real hours of 2026-12-08). A regime consumes its periods in order on each day it pays, whether retained or not; the counters
 * are the days already indemnified over the twelve months before the arrest, the agreement's within its cap of
 * days over twelve months. A clause over the calendar year whose waiting days count in its period (787, art. 7.3, step
 * 9B.4) reads two limits apart: thirty calendar days of each arrest, elapsed from its first day whether paid or not, and
 * thirty days paid a calendar year - the counter, which starts again on 1 January, during an arrest too. A guarantee
 * of the net is a rate of 100 % here: the whole net, against 90 % of the gross then two thirds for the law. What the arrest
 * comes from (step 9E.6) lifts the waiting days: the law's for a work accident (D1226-3), a clause's as it says. Pure: no database, no clock.
 */
final class AgreementSickPay
{
    /**
     * @param string|null $category the category of the employee's level; null (or a clause without that category)
     *                              leaves the law alone
     */
    public static function propose(
        LegalSickPayTerms $legal,
        ?SickPayClause $clause,
        ?string $category,
        \DateTimeImmutable $hiredOn,
        \DateTimeImmutable $firstDay,
        \DateTimeImmutable $lastDay,
        SickPayCounters $counters,
        SickLeaveNature $nature = SickLeaveNature::Illness,
    ): SickPayProposal {
        if ($lastDay < $firstDay) {
            throw new \InvalidArgumentException('An arrest ends on or after its first day.');
        }
        $months = self::seniorityMonths($hiredOn, $firstDay);
        $legalSchedule = $months >= $legal->seniorityMonths
            ? [[$legal->periodDaysFor($months), $legal->firstRate], [$legal->periodDaysFor($months), $legal->secondRate]]
            : [];
        $legalPeriods = array_map(static fn (array $period): int => $period[0], $legalSchedule);
        $legalDays = self::schedule(
            SickPayOrigin::Legal,
            SickLeaveNature::WorkAccident === $nature ? 0 : $legal->waitingDays,
            false,
            $legalSchedule,
            $counters->legal,
            null,
            false,
            false,
            $firstDay,
            $lastDay,
        );

        $terms = $clause?->termsOf($category);
        $periods = $clause?->periodsFor($category, $months, $nature) ?? [];
        $agreementSchedule = array_map(static fn (array $period): array => [$period['days'], $period['rate']], $periods);
        $agreementPeriods = array_map(static fn (array $period): int => $period['days'], $periods);
        $agreementDays = self::schedule(
            SickPayOrigin::Agreement,
            null === $clause || null === $terms || $clause->liftsCarence($nature, $firstDay, $lastDay) ? 0 : $terms['carenceDays'],
            $terms['carenceWorkedDays'] ?? false,
            $agreementSchedule,
            $counters->agreement,
            $terms['capDays12Months'] ?? null,
            $terms['carenceIncluded'] ?? false,
            $clause?->isCalendarYear() ?? false,
            $firstDay,
            $lastDay,
        );

        $days = [];
        foreach ($legalDays as $index => [$day, $legalRight]) {
            $agreementRight = $agreementDays[$index][1];
            $retained = match (true) {
                null === $agreementRight => $legalRight,
                null === $legalRight => $agreementRight,
                default => $agreementRight->rate->isGreaterThan($legalRight->rate) ? $agreementRight : $legalRight,
            };
            $days[] = new SickPayDay($day, $legalRight, $agreementRight, $retained);
        }

        return new SickPayProposal($months, $days, $legalPeriods, $agreementPeriods);
    }

    /** Whole months from the day of hire to the arrest's first day. */
    public static function seniorityMonths(\DateTimeImmutable $hiredOn, \DateTimeImmutable $firstDay): int
    {
        if ($firstDay < $hiredOn) {
            return 0;
        }
        $interval = $hiredOn->diff($firstDay);

        return $interval->y * 12 + $interval->m;
    }

    /**
     * One regime over the arrest: nothing on its waiting days (only the working days count when they are days
     * worked: WorkingDays), then each day the first period with days left (its length less its counter), within the cap of days
     * over twelve months. `$perArrest`: the periods are the arrest's own - every one of its days uses them up, the waiting
     * days first, and no counter shortens them -, the counters bear on the cap alone; `$calendarYear`: the cap is whole
     * again on 1 January.
     *
     * @param list<array{0: int, 1: BigDecimal}> $periods  days and rate of each period; empty: the regime pays nothing
     * @param list<int>                          $counters days already indemnified in each period
     *
     * @return list<array{0: \DateTimeImmutable, 1: ?SickPayRight}>
     */
    private static function schedule(SickPayOrigin $origin, int $waitingDays, bool $waitingWorkedDays, array $periods, array $counters, ?int $cap, bool $perArrest, bool $calendarYear, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array
    {
        $left = [];
        foreach ($periods as $index => [$days]) {
            $left[$index] = $perArrest ? $days : max(0, $days - ($counters[$index] ?? 0));
        }
        $capLeft = null === $cap ? null : max(0, $cap - array_sum($counters));

        $schedule = [];
        $waited = 0;
        for ($day = $firstDay; $day <= $lastDay; $day = $day->modify('+1 day')) {
            $right = null;
            if ($calendarYear && '01-01' === $day->format('m-d')) {
                $capLeft = $cap;
            }
            $paid = $waited >= $waitingDays && (null === $capLeft || $capLeft > 0);
            if ($paid || $perArrest) {
                foreach ($periods as $index => [, $rate]) {
                    if ($left[$index] > 0) {
                        --$left[$index];
                        if ($paid) {
                            $capLeft = null === $capLeft ? null : $capLeft - 1;
                            $right = new SickPayRight($origin, $index + 1, $rate);
                        }
                        break;
                    }
                }
            }
            if (!$waitingWorkedDays || WorkingDays::isWorking($day)) {
                ++$waited;
            }
            $schedule[] = [$day, $right];
        }

        return $schedule;
    }
}
