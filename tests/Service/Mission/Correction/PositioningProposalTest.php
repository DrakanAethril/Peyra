<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Enum\Mission\PositioningLevel;
use App\Service\Mission\Correction\DossierComparison;
use App\Service\Mission\Correction\EntryComparison;
use App\Service\Mission\Correction\PayrollComparison;
use App\Service\Mission\Correction\PieceComparison;
use App\Service\Mission\Correction\PositioningProposal;
use PHPUnit\Framework\TestCase;

final class PositioningProposalTest extends TestCase
{
    public function testTheShareOfWhatIsRightProposesTheLevel(): void
    {
        // 18 entries all right, 2 errors to find both found: 20 / 20.
        self::assertSame(PositioningLevel::Mastered, PositioningProposal::propose(18, 18, 2, 2, 0, 0));
        // 9 right of 10 and the one error found: 10 / 11 = 0,909.
        self::assertSame(PositioningLevel::Mastered, PositioningProposal::propose(10, 9, 1, 1, 0, 0));
        // 11 right of 13, nothing to find: 11 / 13 = 0,846.
        self::assertSame(PositioningLevel::Acquired, PositioningProposal::propose(13, 11, 0, 0, 0, 0));
        // 7 right of 10, an entry in excess counts against: 7 / 11 = 0,636.
        self::assertSame(PositioningLevel::Acquiring, PositioningProposal::propose(10, 7, 0, 0, 1, 0));
        // 3 right of 7, 1 of 3 errors found, a pièce discarded wrongly: 4 / 11 = 0,364.
        self::assertSame(PositioningLevel::NotAcquired, PositioningProposal::propose(7, 3, 3, 1, 0, 1));
        // Exactly 70 %: 7 / 10.
        self::assertSame(PositioningLevel::Acquired, PositioningProposal::propose(10, 7, 0, 0, 0, 0));
    }

    public function testNothingToJudgeProposesNothing(): void
    {
        self::assertNull(PositioningProposal::propose(0, 0, 0, 0, 2, 0));
    }

    /**
     * Review 9A.R1: the payroll compared (level, trial period, notice, indemnity of an employee the answer key changed)
     * weighs on the activities of P4, each point one thing to do more.
     */
    public function testThePayrollWeighsOnTheProposal(): void
    {
        // The payroll entry missing (0 of 1), the four points of the hire right: 4 / 5 = 0,8.
        $missing = new DossierComparison(new EntryComparison([], [], 1), new PieceComparison([], []), true, []);
        self::assertSame(PositioningLevel::NotAcquired, PositioningProposal::of($missing));
        self::assertSame(PositioningLevel::Acquired, PositioningProposal::withPayroll($missing, new PayrollComparison([], 4, 4)));
        // No entry expected, one point of two right: 1 / 2.
        $none = new DossierComparison(new EntryComparison([], [], 0), new PieceComparison([], []), true, []);
        self::assertNull(PositioningProposal::of($none));
        self::assertSame(PositioningLevel::Acquiring, PositioningProposal::withPayroll($none, new PayrollComparison([], 2, 1)));
    }

    /** Review 9A.R2: the list of copies shows the lowest level when the proposal differs by activity. */
    public function testTheListShowsTheLowestLevel(): void
    {
        self::assertSame(PositioningLevel::Acquiring, PositioningProposal::lowest([PositioningLevel::Mastered, null, PositioningLevel::Acquiring]));
        self::assertSame(PositioningLevel::Mastered, PositioningProposal::lowest([PositioningLevel::Mastered]));
        self::assertNull(PositioningProposal::lowest([null]));
    }
}
