<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\FrenchFormat;

/**
 * Which days the dashboard reads (step 5.7), a pure function of the dossier's date and its exercises'
 * bounds. The current window ends on the dossier's date: its month, its calendar quarter or its
 * exercise so far. The previous one is the month or quarter before, whole, or the previous exercise up
 * to the same day a year earlier. A window never leaves its exercise (it starts at the exercise's
 * first day at the earliest: an exercise opens on its own à-nouveaux); a previous window no exercise
 * holds does not exist.
 */
final class DashboardWindows
{
    private const array QUARTERS = [1 => '1er trimestre', 2 => '2e trimestre', 3 => '3e trimestre', 4 => '4e trimestre'];

    /**
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $exercises first and last day of each exercise
     *
     * @return array{0: DashboardWindow, 1: ?DashboardWindow}|null the current window and the previous one; null when no exercise holds the date
     */
    public static function of(\DateTimeImmutable $date, DashboardSpan $span, array $exercises): ?array
    {
        $date = $date->setTime(0, 0);
        $exercise = self::exerciseAt($date, $exercises);
        if (null === $exercise) {
            return null;
        }

        switch ($span) {
            case DashboardSpan::Month:
                $start = $date->modify('first day of this month');
                $previousEnd = $start->modify('-1 day');

                return [
                    self::window($start, $date, $exercise[0], self::monthLabel($start, $date)),
                    self::previous($previousEnd->modify('first day of this month'), $previousEnd, $exercises, self::monthLabel($previousEnd, null)),
                ];
            case DashboardSpan::Quarter:
                $quarter = intdiv((int) $date->format('n') - 1, 3);
                $start = $date->setDate((int) $date->format('Y'), $quarter * 3 + 1, 1);
                $previousEnd = $start->modify('-1 day');
                $previousStart = $start->modify('-3 months');

                return [
                    self::window($start, $date, $exercise[0], self::quarterLabel($start, $date)),
                    self::previous($previousStart, $previousEnd, $exercises, self::quarterLabel($previousStart, null)),
                ];
            case DashboardSpan::Exercise:
                $previousExercise = self::exerciseAt($exercise[0]->modify('-1 day'), $exercises);
                $current = self::window($exercise[0], $date, $exercise[0], 'Exercice au '.FrenchFormat::date($date));
                if (null === $previousExercise) {
                    return [$current, null];
                }
                $sameDay = $date->modify('-1 year');
                $end = $sameDay < $previousExercise[0] ? $previousExercise[0] : ($sameDay > $previousExercise[1] ? $previousExercise[1] : $sameDay);

                return [$current, new DashboardWindow($previousExercise[0], $end, $previousExercise[0], 'Exercice précédent au '.FrenchFormat::date($end))];
        }
    }

    /**
     * The months of the exercise of the date, from its first up to the date's, each cut to the
     * exercise and to the date: the charts' bars and points.
     *
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $exercises
     *
     * @return list<DashboardWindow>
     */
    public static function months(\DateTimeImmutable $date, array $exercises): array
    {
        $date = $date->setTime(0, 0);
        $exercise = self::exerciseAt($date, $exercises);
        if (null === $exercise) {
            return [];
        }
        $months = [];
        for ($month = $exercise[0]->modify('first day of this month'); $month <= $date; $month = $month->modify('first day of next month')) {
            $end = $month->modify('last day of this month');
            $months[] = self::window($month, $end > $date ? $date : $end, $exercise[0], FrenchFormat::period($month));
        }

        return $months;
    }

    /** @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $exercises */
    private static function previous(\DateTimeImmutable $from, \DateTimeImmutable $to, array $exercises, string $label): ?DashboardWindow
    {
        $exercise = self::exerciseAt($to, $exercises);

        return null === $exercise ? null : self::window($from, $to, $exercise[0], $label);
    }

    private static function window(\DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $exerciseStart, string $label): DashboardWindow
    {
        return new DashboardWindow($from < $exerciseStart ? $exerciseStart : $from, $to, $exerciseStart, $label);
    }

    /**
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> $exercises
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    private static function exerciseAt(\DateTimeImmutable $day, array $exercises): ?array
    {
        foreach ($exercises as [$start, $end]) {
            if ($day >= $start->setTime(0, 0) && $day <= $end->setTime(0, 0)) {
                return [$start->setTime(0, 0), $end->setTime(0, 0)];
            }
        }

        return null;
    }

    private static function monthLabel(\DateTimeImmutable $month, ?\DateTimeImmutable $upTo): string
    {
        $label = ucfirst(FrenchFormat::period($month));

        return null === $upTo || $upTo->format('Y-m-d') === $upTo->modify('last day of this month')->format('Y-m-d') ? $label : $label.' au '.FrenchFormat::date($upTo);
    }

    private static function quarterLabel(\DateTimeImmutable $start, ?\DateTimeImmutable $upTo): string
    {
        $label = self::QUARTERS[intdiv((int) $start->format('n') - 1, 3) + 1].' '.$start->format('Y');
        $quarterEnd = $start->modify('+2 months')->modify('last day of this month');

        return null === $upTo || $upTo->format('Y-m-d') === $quarterEnd->format('Y-m-d') ? $label : $label.' au '.FrenchFormat::date($upTo);
    }
}
