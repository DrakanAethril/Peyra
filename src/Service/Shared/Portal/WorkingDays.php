<?php

declare(strict_types=1);

namespace App\Service\Shared\Portal;

/**
 * A deadline of the simulated portals that falls on a Saturday, a Sunday or a public holiday is carried
 * to the next working day (review 3.9: the corporate tax's first instalment of 2026, due on Sunday 15
 * March, is paid on Monday 16 March and on time). Pure: the French public holidays, the movable ones
 * from Easter (Easter Monday, Ascension, Whit Monday). A delay counted in working days starts the day after
 * the event (after(), lot 13: the five of an event reported on the social portal).
 */
final class WorkingDays
{
    public static function carried(\DateTimeImmutable $day): \DateTimeImmutable
    {
        while (!self::isWorking($day)) {
            $day = $day->modify('+1 day');
        }

        return $day;
    }

    /** The last day of a delay of that many working days, the day after `$day` being the first that may count: five after 07/04/2026 end on 14/04. */
    public static function after(\DateTimeImmutable $day, int $days): \DateTimeImmutable
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('A delay is of one working day at least.');
        }
        while ($days > 0) {
            $day = $day->modify('+1 day');
            if (self::isWorking($day)) {
                --$days;
            }
        }

        return $day;
    }

    public static function isWorking(\DateTimeImmutable $day): bool
    {
        if ((int) $day->format('N') >= 6) {
            return false;
        }

        return !\in_array($day->format('m-d'), self::holidays((int) $day->format('Y')), true);
    }

    /** @return list<string> the public holidays of a year, as « mm-dd » */
    public static function holidays(int $year): array
    {
        $easter = self::easter($year);

        return [
            '01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25',
            $easter->modify('+1 day')->format('m-d'),
            $easter->modify('+39 days')->format('m-d'),
            $easter->modify('+50 days')->format('m-d'),
        ];
    }

    /** @return array<string, string> the public holidays of a year with their names, by « mm-dd » */
    public static function holidayNames(int $year): array
    {
        return array_combine(self::holidays($year), ['Jour de l’an', '1er mai', '8 mai', '14 juillet', 'Assomption', 'Toussaint', '11 novembre', 'Noël', 'Lundi de Pâques', 'Ascension', 'Lundi de Pentecôte']);
    }

    /** Easter Sunday of the Gregorian calendar (the anonymous algorithm, Meeus/Jones/Butcher). */
    public static function easter(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(\sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
}
