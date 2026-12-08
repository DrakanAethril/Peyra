<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Service\Shared\Portal\WorkingDays;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What a proposal pays in one month, in hours (step 9A.9a): the rights are calendar days (AgreementSickPay), the salary
 * kept is the hours the employee would have worked on them. A day's hours are the contract's weekly hours over five
 * days, the week being the month's hours × 12 ÷ 52 (151,67 h → 35,00 h → 7,00 h), on Monday to Friday less the public
 * holidays, all taken as days off (WorkingDays; the files carry no working pattern) - the days the month's real hours
 * count (PayslipMonth::realHours(), review 9A.R1), so that a whole month off takes the whole salary. The absence (1210)
 * is every working day of the arrest in the month.
 * Pure: no database, no clock.
 */
final readonly class SickPayMonth
{
    /**
     * @param list<array{right: SickPayRight, from: \DateTimeImmutable, to: \DateTimeImmutable, days: int, workingDays: int, hours: BigDecimal}> $lines
     *                                                                                                                                                  the runs of the proposal within the month
     */
    public function __construct(
        public array $lines,
        public int $absenceDays,
        public BigDecimal $absenceHours,
        public BigDecimal $dailyHours,
    ) {
    }

    public static function of(SickPayProposal $proposal, \DateTimeImmutable $month, BigDecimal|string $monthlyHours): self
    {
        $first = $month->modify('first day of this month')->setTime(0, 0);
        $last = $month->modify('last day of this month')->setTime(0, 0);
        $daily = self::dailyHours($monthlyHours);
        $lines = [];
        foreach ($proposal->runs() as $run) {
            $from = max($run->from, $first);
            $to = min($run->to, $last);
            if ($from > $to) {
                continue;
            }
            $working = self::workingDays($from, $to);
            $lines[] = ['right' => $run->right, 'from' => $from, 'to' => $to, 'days' => (int) $from->diff($to)->days + 1, 'workingDays' => $working, 'hours' => $daily->multipliedBy($working)];
        }
        $absence = 0;
        foreach ($proposal->days as $day) {
            if ($day->day >= $first && $day->day <= $last && self::isWorkingDay($day->day)) {
                ++$absence;
            }
        }

        return new self($lines, $absence, $daily->multipliedBy($absence), $daily);
    }

    /** The hours of a working day: round(round(monthly × 12 ÷ 52, 2) ÷ 5, 2). */
    public static function dailyHours(BigDecimal|string $monthlyHours): BigDecimal
    {
        $weekly = BigDecimal::of($monthlyHours)->multipliedBy(12)->dividedBy(52, 2, RoundingMode::HalfUp);

        return $weekly->dividedBy(5, 2, RoundingMode::HalfUp);
    }

    /** The hours this month for a regime's period (1 the first, 2 the second), zero when the proposal pays none of it. */
    public function hours(SickPayRight $right): BigDecimal
    {
        $hours = BigDecimal::zero();
        foreach ($this->lines as $line) {
            if ($line['right']->origin === $right->origin && $line['right']->period === $right->period) {
                $hours = $hours->plus($line['hours']);
            }
        }

        return $hours;
    }

    /**
     * The rights this month pays, once each (a regime's period may come back after another's run).
     *
     * @return list<SickPayRight>
     */
    public function rights(): array
    {
        $rights = [];
        foreach ($this->lines as $line) {
            $rights[$line['right']->origin->value.$line['right']->period] ??= $line['right'];
        }

        return array_values($rights);
    }

    private static function workingDays(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $count = 0;
        for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
            if (self::isWorkingDay($day)) {
                ++$count;
            }
        }

        return $count;
    }

    private static function isWorkingDay(\DateTimeImmutable $day): bool
    {
        return WorkingDays::isWorking($day);
    }
}
