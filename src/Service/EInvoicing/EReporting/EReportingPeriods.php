<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Enum\EInvoicing\EReportingPeriodState;
use App\Service\Shared\Portal\WorkingDays;

/**
 * The periods of the e-reporting of transactions and their deadlines (lot 6, step 6.3h, pure; plan,
 * donnees/facture-electronique/e-reporting.yaml, `frequencies`): at the réel normal monthly by decade - 1 to
 * 10 due on the 20th, 11 to 20 due on the 30th (the last day of February), 21 to the end due on the 10th of
 * the next month -, at the réel normal quarterly by month due on the 10th of the next, under the franchise by
 * civil bimester due on the 30th of the month after. A due day is its first occurrence after the period's
 * end, bounded by the month's last day, then carried to the next working day (WorkingDays, like the tax
 * portal). Nothing before the dossier's entry into the e-reporting.
 */
final class EReportingPeriods
{
    /** The period holding a day. */
    public static function containing(\DateTimeImmutable $day, EReportingFrequency $frequency): EReportingPeriod
    {
        $day = $day->setTime(0, 0);
        $year = (int) $day->format('Y');
        $month = (int) $day->format('n');
        $first = $day->modify('first day of this month');
        $last = $day->modify('last day of this month');

        return match ($frequency->period) {
            EReportingFrequency::DECADE => match (true) {
                (int) $day->format('j') <= 10 => self::period($frequency, $first, $first->modify('+9 days'), $frequency->dueDays[0]),
                (int) $day->format('j') <= 20 => self::period($frequency, $first->modify('+10 days'), $first->modify('+19 days'), $frequency->dueDays[1]),
                default => self::period($frequency, $first->modify('+20 days'), $last, $frequency->dueDays[2]),
            },
            EReportingFrequency::BIMESTER => self::period(
                $frequency,
                $start = $first->setDate($year, $month - (($month - 1) % 2), 1),
                $start->modify('+1 month')->modify('last day of this month'),
                $frequency->dueDays[0],
            ),
            default => self::period($frequency, $first, $last, $frequency->dueDays[0]),
        };
    }

    /**
     * Every period from the one holding `$from` to the one holding `$to`, oldest first.
     *
     * @return list<EReportingPeriod>
     */
    public static function between(\DateTimeImmutable $from, \DateTimeImmutable $to, EReportingFrequency $frequency): array
    {
        $periods = [];
        $period = self::containing($from, $frequency);
        while ($period->start <= $to) {
            $periods[] = $period;
            $period = self::containing($period->end->modify('+1 day'), $frequency);
        }

        return $periods;
    }

    /**
     * Where a period stands on a day: transmitted (a 300), not over, nothing to transmit, late past its
     * deadline, else to prepare.
     */
    public static function state(EReportingPeriod $period, \DateTimeImmutable $today, bool $hasOperations, bool $filed): EReportingPeriodState
    {
        return match (true) {
            $filed => EReportingPeriodState::Filed,
            $today <= $period->end => EReportingPeriodState::Upcoming,
            !$hasOperations => EReportingPeriodState::Empty,
            $today > $period->dueOn => EReportingPeriodState::Late,
            default => EReportingPeriodState::ToFile,
        };
    }

    /** The first day after the period's end that carries the due day, bounded by its month's last day, carried to a working day. */
    public static function dueOn(\DateTimeImmutable $end, int $dueDay): \DateTimeImmutable
    {
        $month = $end->modify('first day of this month');
        for ($i = 0; $i < 2; ++$i) {
            $day = $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min($dueDay, (int) $month->format('t')));
            if ($day > $end) {
                return WorkingDays::carried($day);
            }
            $month = $month->modify('first day of next month');
        }

        throw new \LogicException('A due day always falls within the month after a period.');
    }

    private static function period(EReportingFrequency $frequency, \DateTimeImmutable $start, \DateTimeImmutable $end, int $dueDay): EReportingPeriod
    {
        return new EReportingPeriod($frequency->period, $start, $end, self::dueOn($end, $dueDay));
    }
}
