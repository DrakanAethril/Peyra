<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

/**
 * The days a loan falls due (step 3.5), pure: `months` after its start, on the same day of the month -
 * the last day of the month when it started on one (a loan released on 30/06 falls due on 31/07,
 * 31/08…), the month's last day when the month is shorter.
 */
final class LoanDates
{
    public static function after(\DateTimeImmutable $start, int $months): \DateTimeImmutable
    {
        $total = (int) $start->format('Y') * 12 + (int) $start->format('n') - 1 + $months;
        $first = $start->setDate(intdiv($total, 12), $total % 12 + 1, 1);
        $last = (int) $first->format('t');
        $day = $start->format('j') === $start->format('t') ? $last : min($last, (int) $start->format('j'));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
    }
}
