<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Enum\Exam\ExamCandidateState;
use App\Service\Exam\ExamClock;
use PHPUnit\Framework\TestCase;

/**
 * A candidate's time (lot 6, step 6.1b), on cases worked out by hand. Times are seconds after a start
 * at T = 1 000 000 (14 h 00 in the sentences below).
 */
final class ExamClockTest extends TestCase
{
    private const int T = 1_000_000;

    public function testGrantedTimeRoundsTheExtraTimeUpToTheMinute(): void
    {
        self::assertSame(120, ExamClock::grantedMinutes(120, 0));
        // 120 × 33 % = 39,6 min → 40: 160 min.
        self::assertSame(160, ExamClock::grantedMinutes(120, 33));
        // 30 × 33 % = 9,9 → 10: 40 min; 45 × 10 % = 4,5 → 5: 50 min; 60 × 25 % = 15 exactly.
        self::assertSame(40, ExamClock::grantedMinutes(30, 33));
        self::assertSame(50, ExamClock::grantedMinutes(45, 10));
        self::assertSame(75, ExamClock::grantedMinutes(60, 25));
        // Extensions are added whole: 120 + 40 + 5.
        self::assertSame(165, ExamClock::grantedMinutes(120, 33, 5));
    }

    public function testWithoutAStartTheCandidateWaits(): void
    {
        $time = ExamClock::at(null, 120, 33, 0, [], null, self::T);

        self::assertSame(ExamCandidateState::Waiting, $time->state);
        self::assertSame(160, $time->grantedMinutes);
        self::assertNull($time->deadline);
        self::assertSame(0, $time->remainingSeconds());
        self::assertFalse($time->acceptsWrite());
    }

    public function testWithoutExtraTimeTheDeadlineIsTheDuration(): void
    {
        // 2 h from 14 h 00: 16 h 00 = T + 7 200. At 15 h 18, 42 min left.
        $time = ExamClock::at(self::T, 120, 0, 0, [], null, self::T + 4_680);

        self::assertSame(ExamCandidateState::Running, $time->state);
        self::assertSame(self::T + 7_200, $time->deadline);
        self::assertSame(2_520, $time->remainingSeconds());
        self::assertTrue($time->acceptsWrite());
        self::assertNull($time->endedAt);
    }

    public function testAThirdMoreGivesFortyMinutesMore(): void
    {
        // 160 min: 16 h 40 = T + 9 600. At 16 h 00 still running, at 16 h 40 finished.
        self::assertSame(ExamCandidateState::Running, ExamClock::at(self::T, 120, 33, 0, [], null, self::T + 7_200)->state);
        $finished = ExamClock::at(self::T, 120, 33, 0, [], null, self::T + 9_600);
        self::assertSame(ExamCandidateState::Finished, $finished->state);
        self::assertSame(self::T + 9_600, $finished->endedAt);
        self::assertFalse($finished->submitted);
    }

    public function testAnExtensionOfFiveMinutesMovesTheDeadline(): void
    {
        $time = ExamClock::at(self::T, 120, 0, 5, [], null, self::T + 7_200);

        self::assertSame(ExamCandidateState::Running, $time->state);
        self::assertSame(self::T + 7_500, $time->deadline);
        self::assertSame(300, $time->remainingSeconds());
    }

    public function testASuspensionOfTenMinutesDuringTheExamIsGivenBack(): void
    {
        // Suspended from 14 h 30 to 14 h 40: the deadline moves from 16 h 00 to 16 h 10.
        $time = ExamClock::at(self::T, 120, 0, 0, [[self::T + 1_800, self::T + 2_400]], null, self::T + 3_000);

        self::assertSame(self::T + 7_800, $time->deadline);
        self::assertSame(ExamCandidateState::Running, $time->state);
    }

    public function testASuspensionStartedBeforeAnIndividualStartCountsFromTheStart(): void
    {
        // The session was suspended from 13 h 50 to 14 h 10; this candidate started at 14 h 00:
        // only the ten minutes after their start are given back - 16 h 10.
        $time = ExamClock::at(self::T, 120, 0, 0, [[self::T - 600, self::T + 600]], null, self::T + 1_200);
        self::assertSame(self::T + 7_800, $time->deadline);

        // One that ended before their start gives nothing back.
        self::assertSame(self::T + 7_200, ExamClock::at(self::T, 120, 0, 0, [[self::T - 1_200, self::T - 600]], null, self::T + 60)->deadline);
    }

    public function testASuspensionAfterTheCandidateFinishedDoesNotCount(): void
    {
        // A 30-minute oral from 14 h 00 ends at 14 h 30; the session is suspended at 14 h 45 for
        // another candidate's incident: this one stays finished at 14 h 30.
        $time = ExamClock::at(self::T, 30, 0, 0, [[self::T + 2_700, null]], null, self::T + 3_000);

        self::assertSame(ExamCandidateState::Finished, $time->state);
        self::assertSame(self::T + 1_800, $time->deadline);
        self::assertSame(self::T + 1_800, $time->endedAt);
    }

    public function testAnOpenSuspensionFreezesTheTimeLeft(): void
    {
        // 2 h from 14 h 00, suspended since 15 h 00: 60 min left at 15 h 05 and still at 15 h 30.
        $suspensions = [[self::T + 3_600, null]];
        $at1505 = ExamClock::at(self::T, 120, 0, 0, $suspensions, null, self::T + 3_900);
        $at1530 = ExamClock::at(self::T, 120, 0, 0, $suspensions, null, self::T + 5_400);

        self::assertSame(ExamCandidateState::Suspended, $at1505->state);
        self::assertSame(3_600, $at1505->remainingSeconds());
        self::assertSame(3_600, $at1530->remainingSeconds());
        self::assertSame(self::T + 9_000, $at1530->deadline);
        self::assertFalse($at1530->acceptsWrite());
        self::assertTrue($at1530->isUnderWay());

        // Resumed at 15 h 40: the 40 minutes are given back, deadline 16 h 40.
        $resumed = ExamClock::at(self::T, 120, 0, 0, [[self::T + 3_600, self::T + 6_000]], null, self::T + 6_060);
        self::assertSame(ExamCandidateState::Running, $resumed->state);
        self::assertSame(self::T + 9_600, $resumed->deadline);
    }

    public function testAHandInBeforeTheDeadlineEndsTheTime(): void
    {
        // Handed in at 15 h 47 of a 2 h exam.
        $time = ExamClock::at(self::T, 120, 0, 0, [], self::T + 6_420, self::T + 6_500);

        self::assertSame(ExamCandidateState::Finished, $time->state);
        self::assertTrue($time->submitted);
        self::assertSame(self::T + 6_420, $time->endedAt);
        self::assertSame(self::T + 7_200, $time->deadline);
        self::assertSame(0, $time->remainingSeconds());
        self::assertFalse($time->acceptsWrite());
    }

    public function testAWriteArrivingWithinFiveSecondsOfTheDeadlinePasses(): void
    {
        // Deadline 16 h 00: at 16 h 00 min 04 s the time is up, but a write is still let in; at 05 s, no more.
        $at4 = ExamClock::at(self::T, 120, 0, 0, [], null, self::T + 7_204);
        $at5 = ExamClock::at(self::T, 120, 0, 0, [], null, self::T + 7_205);

        self::assertSame(ExamCandidateState::Finished, $at4->state);
        self::assertSame(self::T + 7_200, $at4->endedAt);
        self::assertTrue($at4->acceptsWrite());
        self::assertFalse($at5->acceptsWrite());
    }
}
