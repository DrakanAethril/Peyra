<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Exam\ExamPresenceState;

/**
 * A candidate's presence, a pure function over primitives (lot 6, step 6.1d): real times in epoch
 * seconds. The candidate's page asks for its state every 30 seconds (every 5 on the waiting page), and
 * each asking notes when it was seen; a page silent for more than SILENCE_SECONDS is absent.
 *
 * - presence: never seen; seen less than SILENCE_SECONDS ago - « prêt » on the waiting page (their time
 *   not started), « connecté » otherwise -; else absent since so many whole minutes, unless their time is
 *   over: a candidate who handed in or reached the deadline is not missing, their page is closed;
 * - a **resumption** is an asking that follows a silence during which the candidate's time ran for more
 *   than SILENCE_SECONDS: the silence counted from their last asking or their start, whichever is later,
 *   to now, less what suspensions of the session took of it - nothing outside the candidate's time counts.
 *   It is offered back rounded up to the minute. A cut does not stop the time: the teacher decides.
 */
final class ExamPresence
{
    public const int SILENCE_SECONDS = 90;

    public static function of(?int $lastSeen, bool $waiting, int $now, bool $finished = false): ExamPresenceReading
    {
        if (null === $lastSeen) {
            return new ExamPresenceReading(ExamPresenceState::NeverSeen, null);
        }
        $silence = $now - $lastSeen;
        if ($silence < self::SILENCE_SECONDS) {
            return new ExamPresenceReading($waiting ? ExamPresenceState::Ready : ExamPresenceState::Connected, null);
        }
        if ($finished) {
            return new ExamPresenceReading(ExamPresenceState::Left, null);
        }

        return new ExamPresenceReading(ExamPresenceState::Absent, intdiv($silence, 60));
    }

    /**
     * The time the candidate's clock ran between `$from` and `$to`: the span less its overlap with each
     * suspension (an open one runs to `$to`).
     *
     * @param list<array{int, int|null}> $suspensions each [start, end or null while open]
     */
    public static function ranSeconds(int $from, int $to, array $suspensions): int
    {
        if ($to <= $from) {
            return 0;
        }
        // Overlapping suspensions are merged first, so no second is taken twice.
        $spans = [];
        foreach ($suspensions as [$start, $end]) {
            $start = max($start, $from);
            $end = min($end ?? $to, $to);
            if ($end > $start) {
                $spans[] = [$start, $end];
            }
        }
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $held = 0;
        $reached = $from;
        foreach ($spans as [$start, $end]) {
            $start = max($start, $reached);
            if ($end > $start) {
                $held += $end - $start;
                $reached = $end;
            }
        }

        return $to - $from - $held;
    }

    /**
     * The resumption this asking makes, or null: the candidate was seen before, their time started and is
     * under way at `$now`, and it ran for more than SILENCE_SECONDS since they were last seen.
     *
     * @param list<array{int, int|null}> $suspensions
     */
    public static function resumption(?int $lastSeen, ?int $start, bool $underWay, array $suspensions, int $now): ?ExamResumption
    {
        if (null === $lastSeen || null === $start || !$underWay) {
            return null;
        }
        $from = max($lastSeen, $start);
        $lost = self::ranSeconds($from, $now, $suspensions);
        if ($lost <= self::SILENCE_SECONDS) {
            return null;
        }

        return new ExamResumption($from, $now, $lost, intdiv($lost + 59, 60));
    }
}
