<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\SickPayOrigin;

/**
 * The counters of an arrest, replayed from the arrests the validated payslips carried (step 9A.9a): nothing derived is
 * stored. The past arrests are grouped by their first day (two months' payslips of one arrest carry the same), proposed
 * again in order - each with the counters of those before it, under the terms of its first payslip - and each regime
 * counts, per period, the days it would have paid (retained or not, as AgreementSickPay consumes them) that fall in a
 * month a validated payslip paid and within its rolling months before the arrest's first day: the law's
 * (D1226-4) and the clause's, or its calendar year (787: from 1 January of the arrest's first day). Pure: no database, no clock.
 */
final class SickPayHistory
{
    /**
     * @param list<PastSickLeave> $past                   the arrests of the employee's validated payslips, in any order
     * @param int                 $legalRollingMonths     the law's months for the arrest asked about
     * @param int|null            $agreementRollingMonths the clause's, null without one or over the calendar year
     * @param bool                $agreementCalendarYear  the clause counts the calendar year of the arrest's first day
     */
    public static function counters(array $past, \DateTimeImmutable $hiredOn, \DateTimeImmutable $firstDay, int $legalRollingMonths, ?int $agreementRollingMonths, bool $agreementCalendarYear = false): SickPayCounters
    {
        $replayed = [];
        foreach (self::arrests($past, $firstDay) as $arrest) {
            $counters = self::count($replayed, $arrest['first']->from, $arrest['first']->legal->rollingMonths, $arrest['first']->clause?->countedSince($arrest['first']->from));
            $proposal = AgreementSickPay::propose($arrest['first']->legal, $arrest['first']->clause, $arrest['first']->category, $hiredOn, $arrest['first']->from, $arrest['to'], $counters, $arrest['first']->nature);
            foreach ($proposal->days as $day) {
                if (isset($arrest['months'][$day->day->format('Y-m')])) {
                    $replayed[] = $day;
                }
            }
        }

        $agreementSince = match (true) {
            $agreementCalendarYear => $firstDay->modify('first day of January this year'),
            null !== $agreementRollingMonths => $firstDay->modify(\sprintf('-%d months', $agreementRollingMonths)),
            default => null,
        };

        return self::count($replayed, $firstDay, $legalRollingMonths, $agreementSince);
    }

    /**
     * The arrests begun before that day, by first day: the payslip of their earliest month, their latest last day, the
     * months paid.
     *
     * @param list<PastSickLeave> $past
     *
     * @return list<array{first: PastSickLeave, to: \DateTimeImmutable, months: array<string, true>}>
     */
    private static function arrests(array $past, \DateTimeImmutable $before): array
    {
        usort($past, static fn (PastSickLeave $a, PastSickLeave $b): int => [$a->from, $a->month] <=> [$b->from, $b->month]);
        $arrests = [];
        foreach ($past as $leave) {
            if ($leave->from >= $before) {
                continue;
            }
            $key = $leave->from->format('Y-m-d');
            $arrests[$key] ??= ['first' => $leave, 'to' => $leave->to, 'months' => []];
            $arrests[$key]['to'] = max($arrests[$key]['to'], $leave->to);
            $arrests[$key]['months'][$leave->month->format('Y-m')] = true;
        }

        return array_values($arrests);
    }

    /**
     * Each regime's days per period within its window before that day.
     *
     * @param list<SickPayDay> $days
     */
    private static function count(array $days, \DateTimeImmutable $firstDay, int $legalMonths, ?\DateTimeImmutable $agreementSince): SickPayCounters
    {
        $counters = [SickPayOrigin::Legal->value => [], SickPayOrigin::Agreement->value => []];
        $windows = [SickPayOrigin::Legal->value => $firstDay->modify(\sprintf('-%d months', $legalMonths)), SickPayOrigin::Agreement->value => $agreementSince];
        foreach ($days as $day) {
            foreach ([$day->legal, $day->agreement] as $right) {
                $since = null === $right ? null : $windows[$right->origin->value];
                if (null !== $right && null !== $since && $day->day >= $since && $day->day < $firstDay) {
                    $counters[$right->origin->value][$right->period - 1] = ($counters[$right->origin->value][$right->period - 1] ?? 0) + 1;
                }
            }
        }

        return new SickPayCounters(self::list($counters[SickPayOrigin::Legal->value]), self::list($counters[SickPayOrigin::Agreement->value]));
    }

    /**
     * @param array<int, int> $byPeriod
     *
     * @return list<int>
     */
    private static function list(array $byPeriod): array
    {
        $list = [];
        for ($index = 0, $last = [] === $byPeriod ? -1 : max(array_keys($byPeriod)); $index <= $last; ++$index) {
            $list[] = $byPeriod[$index] ?? 0;
        }

        return $list;
    }
}
