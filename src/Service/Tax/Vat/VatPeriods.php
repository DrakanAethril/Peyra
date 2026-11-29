<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The periods of VAT returns over an exercise (step 3.1a): every calendar month, or quarter, that has a
 * day in it - a return follows the calendar. Pure.
 */
final class VatPeriods
{
    /** @return list<VatPeriod> */
    public static function over(\DateTimeImmutable $from, \DateTimeImmutable $to, int $months): array
    {
        $month = (int) $from->format('n');
        $start = $from->setDate((int) $from->format('Y'), $month - (($month - 1) % $months), 1)->setTime(0, 0);
        $periods = [];
        while ($start <= $to) {
            $next = $start->modify(\sprintf('+%d months', $months));
            $periods[] = new VatPeriod($start, $next->modify('-1 day'));
            $start = $next;
        }

        return $periods;
    }

    /** The period of a day. */
    public static function of(\DateTimeImmutable $day, int $months): VatPeriod
    {
        return self::over($day, $day, $months)[0];
    }
}
