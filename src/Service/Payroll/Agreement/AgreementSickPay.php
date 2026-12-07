<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\SickPayOrigin;
use App\Service\Payroll\Agreement\Clause\SickPayClause;
use Brick\Math\BigDecimal;

/**
 * The employer's complement in sickness, day by day (conception § 16.3, step 9A.8). Two regimes run side by side
 * over the calendar days of one arrest - the law's (L1226-1, D1226-1 to D1226-4) and the agreement's clause
 * `sick_pay` for the employee's category - each with its own waiting days counted from the arrest's first day, its
 * seniority read on that first day (whole months from the hire), its periods and its counters; **the higher rate
 * of the day is retained**, the law on a tie. Days are calendar days (neither the law nor the clauses of 3222 say
 * otherwise). A regime consumes its periods in order on each day it pays, whether retained or not; the counters
 * are the days already indemnified over the twelve months before the arrest, the agreement's within its cap of
 * days over twelve months. Pure: no database, no clock.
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
            $legal->waitingDays,
            $legalSchedule,
            $counters->legal,
            null,
            $firstDay,
            $lastDay,
        );

        $terms = null === $clause || null === $category ? null : ($clause->byCategory[$category] ?? null);
        $agreementPeriods = [];
        $agreementSchedule = [];
        if (null !== $terms && $months >= $clause->seniorityMonths) {
            $years = intdiv($months, 12);
            foreach ($terms['bands'] as $band) {
                if ($years >= $band['fromYears'] && (null === $band['toYears'] || $years < $band['toYears'])) {
                    $agreementSchedule = array_map(static fn (array $period): array => [$period['days'], $period['rate']], $band['periods']);
                    $agreementPeriods = array_map(static fn (array $period): int => $period['days'], $band['periods']);
                }
            }
        }
        $agreementDays = self::schedule(
            SickPayOrigin::Agreement,
            null === $terms ? 0 : $terms['carenceDays'],
            $agreementSchedule,
            $counters->agreement,
            $terms['capDays12Months'] ?? null,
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
    private static function seniorityMonths(\DateTimeImmutable $hiredOn, \DateTimeImmutable $firstDay): int
    {
        if ($firstDay < $hiredOn) {
            return 0;
        }
        $interval = $hiredOn->diff($firstDay);

        return $interval->y * 12 + $interval->m;
    }

    /**
     * One regime over the arrest: nothing on its waiting days, then each day the first period with days left
     * (its length less its counter), within the cap of days over twelve months.
     *
     * @param list<array{0: int, 1: BigDecimal}> $periods  days and rate of each period; empty: the regime pays nothing
     * @param list<int>                          $counters days already indemnified in each period
     *
     * @return list<array{0: \DateTimeImmutable, 1: ?SickPayRight}>
     */
    private static function schedule(SickPayOrigin $origin, int $waitingDays, array $periods, array $counters, ?int $cap, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array
    {
        $left = [];
        foreach ($periods as $index => [$days]) {
            $left[$index] = max(0, $days - ($counters[$index] ?? 0));
        }
        $capLeft = null === $cap ? null : max(0, $cap - array_sum($counters));

        $schedule = [];
        for ($day = $firstDay, $rank = 1; $day <= $lastDay; $day = $day->modify('+1 day'), ++$rank) {
            $right = null;
            if ($rank > $waitingDays && (null === $capLeft || $capLeft > 0)) {
                foreach ($periods as $index => [, $rate]) {
                    if ($left[$index] > 0) {
                        --$left[$index];
                        if (null !== $capLeft) {
                            --$capLeft;
                        }
                        $right = new SickPayRight($origin, $index + 1, $rate);
                        break;
                    }
                }
            }
            $schedule[] = [$day, $right];
        }

        return $schedule;
    }
}
