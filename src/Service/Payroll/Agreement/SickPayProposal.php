<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\SickPayOrigin;

/**
 * The proposal for one arrest (step 9A.8): every calendar day with what each regime pays and what is retained,
 * the periods each regime gives this employee, and the days each regime consumed - what its counters grow by.
 */
final readonly class SickPayProposal
{
    /**
     * @param list<SickPayDay> $days               from the arrest's first day to its last
     * @param list<int>        $legalPeriods       the legal regime's days per period; empty without its seniority
     * @param list<int>        $agreementPeriods   the agreement's days per period for the employee's band; empty
     *                                             without a clause, a category, the seniority or a band
     */
    public function __construct(
        public int $seniorityMonths,
        public array $days,
        public array $legalPeriods,
        public array $agreementPeriods,
    ) {
    }

    /**
     * Consecutive days retained under the same right, in order: the lines a payslip receives.
     *
     * @return list<SickPayRun>
     */
    public function runs(): array
    {
        $runs = [];
        $current = null;
        foreach ($this->days as $day) {
            $right = $day->retained;
            if (null !== $current && null !== $right && $current['right']->sameAs($right) && $current['to']->modify('+1 day') == $day->day) {
                $current['to'] = $day->day;
                ++$current['days'];
                continue;
            }
            if (null !== $current) {
                $runs[] = new SickPayRun($current['right'], $current['from'], $current['to'], $current['days']);
                $current = null;
            }
            if (null !== $right) {
                $current = ['right' => $right, 'from' => $day->day, 'to' => $day->day, 'days' => 1];
            }
        }
        if (null !== $current) {
            $runs[] = new SickPayRun($current['right'], $current['from'], $current['to'], $current['days']);
        }

        return $runs;
    }

    /**
     * The days of each period a regime would have paid during the arrest, retained or not: both regimes run side
     * by side, so each counts its own days.
     *
     * @return list<int>
     */
    public function consumed(SickPayOrigin $origin): array
    {
        $periods = SickPayOrigin::Legal === $origin ? $this->legalPeriods : $this->agreementPeriods;
        $consumed = array_fill(0, \count($periods), 0);
        foreach ($this->days as $day) {
            $right = SickPayOrigin::Legal === $origin ? $day->legal : $day->agreement;
            if (null !== $right) {
                ++$consumed[$right->period - 1];
            }
        }

        return $consumed;
    }
}
