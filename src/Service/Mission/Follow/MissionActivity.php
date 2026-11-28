<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

/**
 * The student's activity on a mission, as the live follow-up reads it (step 2.10; design-ux.md
 * § 4.10, « Bloqué »), pure over real times - audit times, never a business date:
 *
 * - note(): a gesture of the student. A pause longer than PAUSE_MINUTES starts a new stretch of
 *   work (`activeSince`); the count of tasks done growing is progress (`progressedAt`).
 * - blockedMinutes(): « plus de 20 minutes actives sans progression sur la tâche en cours » -
 *   while the student is still at work (a gesture in the last ACTIVE_MINUTES), the minutes since
 *   the later of the stretch's start and the last progress, from BLOCKED_MINUTES on; null
 *   otherwise, and always once handed in or every task done.
 */
final class MissionActivity
{
    public const int PAUSE_MINUTES = 20;
    public const int ACTIVE_MINUTES = 10;
    public const int BLOCKED_MINUTES = 20;

    /**
     * @return array{lastActiveAt: \DateTimeImmutable, activeSince: \DateTimeImmutable, progressedAt: ?\DateTimeImmutable, doneCount: int}
     */
    public static function note(?\DateTimeImmutable $lastActiveAt, ?\DateTimeImmutable $activeSince, ?\DateTimeImmutable $progressedAt, int $doneBefore, int $doneNow, \DateTimeImmutable $now): array
    {
        $paused = null === $lastActiveAt || null === $activeSince || self::minutes($lastActiveAt, $now) > self::PAUSE_MINUTES;

        return [
            'lastActiveAt' => $now,
            'activeSince' => $paused ? $now : $activeSince,
            'progressedAt' => $doneNow > $doneBefore ? $now : $progressedAt,
            'doneCount' => $doneNow,
        ];
    }

    public static function blockedMinutes(?\DateTimeImmutable $lastActiveAt, ?\DateTimeImmutable $activeSince, ?\DateTimeImmutable $progressedAt, bool $finished, \DateTimeImmutable $now): ?int
    {
        if ($finished || null === $lastActiveAt || null === $activeSince || self::minutes($lastActiveAt, $now) > self::ACTIVE_MINUTES) {
            return null;
        }
        $since = null !== $progressedAt && $progressedAt > $activeSince ? $progressedAt : $activeSince;
        $minutes = self::minutes($since, $now);

        return $minutes >= self::BLOCKED_MINUTES ? $minutes : null;
    }

    /** Whole minutes from one moment to a later one (0 when it is not later). */
    private static function minutes(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return max(0, intdiv($to->getTimestamp() - $from->getTimestamp(), 60));
    }
}
