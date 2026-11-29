<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Follow;

use App\Service\Mission\Follow\MissionActivity;
use PHPUnit\Framework\TestCase;

/**
 * « Bloqué » (step 2.10; design-ux.md § 4.10): more than 20 active minutes without progress. Times
 * written by hand: a student starts at 10:00, ticks a task at 10:12, keeps working without progress.
 */
final class MissionActivityTest extends TestCase
{
    public function testAFirstGestureStartsAStretchOfWork(): void
    {
        $note = MissionActivity::note(null, null, null, 0, 0, self::at('10:00'));

        self::assertEquals(['lastActiveAt' => self::at('10:00'), 'activeSince' => self::at('10:00'), 'progressedAt' => null, 'doneCount' => 0], $note);
    }

    public function testAGestureWithinTwentyMinutesContinuesTheStretchAndATaskDoneIsProgress(): void
    {
        $note = MissionActivity::note(self::at('10:05'), self::at('10:00'), null, 0, 1, self::at('10:12'));

        self::assertEquals(['lastActiveAt' => self::at('10:12'), 'activeSince' => self::at('10:00'), 'progressedAt' => self::at('10:12'), 'doneCount' => 1], $note);
    }

    public function testAPauseOfMoreThanTwentyMinutesStartsANewStretch(): void
    {
        $note = MissionActivity::note(self::at('10:05'), self::at('10:00'), self::at('10:03'), 1, 1, self::at('10:26'));

        self::assertEquals(['lastActiveAt' => self::at('10:26'), 'activeSince' => self::at('10:26'), 'progressedAt' => self::at('10:03'), 'doneCount' => 1], $note);
    }

    public function testATaskUndoneIsNoProgress(): void
    {
        $note = MissionActivity::note(self::at('10:05'), self::at('10:00'), self::at('10:03'), 2, 1, self::at('10:06'));

        self::assertEquals(self::at('10:03'), $note['progressedAt']);
        self::assertSame(1, $note['doneCount']);
    }

    public function testBlockedFromTwentyMinutesWithoutProgressWhileStillAtWork(): void
    {
        // Progress at 10:12, still active at 10:40: blocked for 30 minutes at 10:42.
        self::assertSame(30, MissionActivity::blockedMinutes(self::at('10:40'), self::at('10:00'), self::at('10:12'), false, self::at('10:42')));
        // 19 minutes after the progress: not yet.
        self::assertNull(MissionActivity::blockedMinutes(self::at('10:30'), self::at('10:00'), self::at('10:12'), false, self::at('10:31')));
        // Never any progress: counted from the start of the stretch.
        self::assertSame(25, MissionActivity::blockedMinutes(self::at('10:24'), self::at('10:00'), null, false, self::at('10:25')));
        // A progress before the stretch began counts from the stretch.
        self::assertSame(21, MissionActivity::blockedMinutes(self::at('11:20'), self::at('11:00'), self::at('10:12'), false, self::at('11:21')));
    }

    public function testNeverBlockedAwayFinishedOrBeforeAnyGesture(): void
    {
        // Last gesture eleven minutes ago: no longer at work.
        self::assertNull(MissionActivity::blockedMinutes(self::at('10:30'), self::at('10:00'), null, false, self::at('10:41')));
        self::assertNull(MissionActivity::blockedMinutes(self::at('10:40'), self::at('10:00'), null, true, self::at('10:42')));
        self::assertNull(MissionActivity::blockedMinutes(null, null, null, false, self::at('10:42')));
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-26 '.$time);
    }
}
