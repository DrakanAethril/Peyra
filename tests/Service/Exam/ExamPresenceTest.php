<?php

declare(strict_types=1);

namespace App\Tests\Service\Exam;

use App\Enum\Exam\ExamPresenceState;
use App\Service\Exam\ExamPresence;
use PHPUnit\Framework\TestCase;

/**
 * A candidate's presence and their resumptions (lot 6, step 6.1d), on cases worked out by hand. Times are
 * seconds after a start at T = 1 000 000 (14 h 00 in the sentences below).
 */
final class ExamPresenceTest extends TestCase
{
    private const int T = 1_000_000;

    public function testPresenceAtTheThresholds(): void
    {
        self::assertSame(ExamPresenceState::NeverSeen, ExamPresence::of(null, true, self::T)->state);
        self::assertSame('jamais vu', ExamPresence::of(null, false, self::T)->text());
        // Seen 89 s ago on the waiting page: ready; under way: connected.
        self::assertSame(ExamPresenceState::Ready, ExamPresence::of(self::T - 89, true, self::T)->state);
        self::assertSame('connecté', ExamPresence::of(self::T - 89, false, self::T)->text());
        // 90 s of silence is absence; 4 min 59 s reads « 4 min ».
        self::assertSame(ExamPresenceState::Absent, ExamPresence::of(self::T - 90, false, self::T)->state);
        self::assertSame(1, ExamPresence::of(self::T - 90, false, self::T)->absentMinutes);
        self::assertSame("absent depuis 4\u{00A0}min", ExamPresence::of(self::T - 299, false, self::T)->text());
        // Silent 3 h 02: « absent depuis 3 h 02 », not « 182 min ».
        self::assertSame("absent depuis 3\u{00A0}h\u{00A0}02", ExamPresence::of(self::T - 10_920, false, self::T)->text());
    }

    public function testACandidateWhoseTimeIsOverIsNotAbsent(): void
    {
        // Handed in or at the deadline, silent for an hour: their page is closed, not « absent depuis 60 min ».
        self::assertSame(ExamPresenceState::Left, ExamPresence::of(self::T - 3600, false, self::T, true)->state);
        self::assertSame('page fermée', ExamPresence::of(self::T - 3600, false, self::T, true)->text());
        // Still on the page after handing in: connected; never seen stays never seen.
        self::assertSame(ExamPresenceState::Connected, ExamPresence::of(self::T - 10, false, self::T, true)->state);
        self::assertSame(ExamPresenceState::NeverSeen, ExamPresence::of(null, false, self::T, true)->state);
    }

    public function testASilenceOfMoreThanNinetySecondsIsAResumption(): void
    {
        // Seen at 14 h 05, seen again at 14 h 11: 360 s → 6 min.
        $resumption = ExamPresence::resumption(self::T + 300, self::T, true, [], self::T + 660);
        self::assertNotNull($resumption);
        self::assertSame([self::T + 300, self::T + 660, 360, 6], [$resumption->from, $resumption->to, $resumption->lostSeconds, $resumption->minutes]);
        // 6 min 01 s rounds up to 7.
        self::assertSame(7, ExamPresence::resumption(self::T + 300, self::T, true, [], self::T + 661)?->minutes);
        // 90 s exactly is not more than 90: no resumption; 91 s is, rounded up to 2 min.
        self::assertNull(ExamPresence::resumption(self::T + 300, self::T, true, [], self::T + 390));
        self::assertSame(2, ExamPresence::resumption(self::T + 300, self::T, true, [], self::T + 391)?->minutes);
    }

    public function testNothingOutsideTheCandidatesTimeCounts(): void
    {
        // Never seen before: a first sighting, not a resumption.
        self::assertNull(ExamPresence::resumption(null, self::T, true, [], self::T + 600));
        // Not started, or no longer under way (handed in, time up): nothing to give back.
        self::assertNull(ExamPresence::resumption(self::T - 600, null, false, [], self::T));
        self::assertNull(ExamPresence::resumption(self::T + 300, self::T, false, [], self::T + 900));
        // Seen on the waiting page at 13 h 50, back at 14 h 04: only the 4 min since the start count.
        self::assertSame(240, ExamPresence::resumption(self::T - 600, self::T, true, [], self::T + 240)?->lostSeconds);
        // Seen at 14 h 05, a suspension from 14 h 07 to 14 h 10, back at 14 h 12: 7 min less 3 = 4 min.
        self::assertSame(240, ExamPresence::resumption(self::T + 300, self::T, true, [[self::T + 420, self::T + 600]], self::T + 720)?->lostSeconds);
        // Back during a suspension still open since 14 h 06: only 14 h 05 to 14 h 06 ran - 60 s, no resumption.
        self::assertNull(ExamPresence::resumption(self::T + 300, self::T, true, [[self::T + 360, null]], self::T + 900));
    }

    public function testOverlappingSuspensionsAreNotTakenTwice(): void
    {
        // 14 h 00 to 14 h 10, suspended 14 h 02-14 h 05 and 14 h 04-14 h 06: held 4 min, ran 6.
        self::assertSame(360, ExamPresence::ranSeconds(self::T, self::T + 600, [[self::T + 120, self::T + 300], [self::T + 240, self::T + 360]]));
        // A suspension wholly before the span takes nothing.
        self::assertSame(600, ExamPresence::ranSeconds(self::T, self::T + 600, [[self::T - 300, self::T - 60]]));
        self::assertSame(0, ExamPresence::ranSeconds(self::T, self::T, []));
    }
}
