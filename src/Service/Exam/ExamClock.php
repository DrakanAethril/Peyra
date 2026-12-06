<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Exam\ExamCandidateState;

/**
 * A candidate's time, a pure function over primitives (lot 6, step 6.1b): real times in epoch seconds,
 * never the dossier's date - an exam is not a business calculation.
 *
 * - granted = duration + the extra time, **rounded up to the minute** (120 min at 33 %: 160 min), +
 *   the minutes of the extensions;
 * - deadline = start + granted, plus, for each suspension taken in order of its start, its part after
 *   the start, when it begins before the deadline reached so far; an open suspension counts up to now, so
 *   the time left does not move while it lasts; one that begins after the deadline does not count;
 * - state: waiting (no start), finished (handed in, or now at or past the deadline), suspended (an open
 *   suspension holds it), else running.
 *
 * A write that left before the deadline and arrived just after it gets GRACE_SECONDS more
 * (ExamTime::acceptsWrite()); the deadline shown stays the deadline.
 */
final class ExamClock
{
    public const int GRACE_SECONDS = 5;

    /** The minutes granted: the duration, the extra time rounded up to the minute, the extensions. */
    public static function grantedMinutes(int $durationMinutes, int $extraTimePercent, int $extensionMinutes = 0): int
    {
        return $durationMinutes + intdiv($durationMinutes * $extraTimePercent + 99, 100) + $extensionMinutes;
    }

    /**
     * @param list<array{int, int|null}> $suspensions each [start, end or null while open]
     */
    public static function at(?int $start, int $durationMinutes, int $extraTimePercent, int $extensionMinutes, array $suspensions, ?int $submittedAt, int $now): ExamTime
    {
        $granted = self::grantedMinutes($durationMinutes, $extraTimePercent, $extensionMinutes);
        if (null === $start) {
            return new ExamTime(ExamCandidateState::Waiting, $granted, null, null, false, $now);
        }
        usort($suspensions, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $deadline = $start + $granted * 60;
        $held = false;
        foreach ($suspensions as [$from, $to]) {
            $from = max($from, $start);
            if ($from >= $deadline) {
                continue;
            }
            $until = $to ?? max($from, $now);
            if (null === $to && $from <= $now && (null === $submittedAt || $submittedAt > $from)) {
                $held = true;
            }
            $deadline += max(0, $until - $from);
        }
        if (null !== $submittedAt) {
            return new ExamTime(ExamCandidateState::Finished, $granted, $deadline, $submittedAt, true, $now);
        }
        if ($now >= $deadline) {
            return new ExamTime(ExamCandidateState::Finished, $granted, $deadline, $deadline, false, $now);
        }

        return new ExamTime($held ? ExamCandidateState::Suspended : ExamCandidateState::Running, $granted, $deadline, null, false, $now);
    }
}
