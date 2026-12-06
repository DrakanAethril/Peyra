<?php

declare(strict_types=1);

namespace App\Service\Exam;

use App\Enum\Exam\ExamCandidateState;

/**
 * A candidate's time at one instant (lot 6, step 6.1b), as ExamClock reads it: their state, the
 * minutes granted, the deadline (null before their start), the instant their time ended (the hand-in,
 * else the deadline; null while it runs) - all real times in epoch seconds.
 */
final readonly class ExamTime
{
    public function __construct(
        public ExamCandidateState $state,
        public int $grantedMinutes,
        public ?int $deadline,
        public ?int $endedAt,
        public bool $submitted,
        public int $now,
    ) {
    }

    public function isWaiting(): bool
    {
        return ExamCandidateState::Waiting === $this->state;
    }

    public function isRunning(): bool
    {
        return ExamCandidateState::Running === $this->state;
    }

    public function isSuspended(): bool
    {
        return ExamCandidateState::Suspended === $this->state;
    }

    public function isFinished(): bool
    {
        return ExamCandidateState::Finished === $this->state;
    }

    /** Started and not finished: the dossier is the candidate's to work in, or held by a suspension. */
    public function isUnderWay(): bool
    {
        return $this->isRunning() || $this->isSuspended();
    }

    /** Seconds left before the deadline: frozen while a suspension holds it, 0 once finished. */
    public function remainingSeconds(): int
    {
        return null === $this->deadline || $this->isFinished() ? 0 : max(0, $this->deadline - $this->now);
    }

    /**
     * Whether the candidate's write is let in: while their time runs, and - for a write that left
     * before the deadline and arrived just after it - during the grace seconds that follow, unless
     * they handed in. Never during a suspension.
     */
    public function acceptsWrite(): bool
    {
        return $this->isRunning()
            || ($this->isFinished() && !$this->submitted && null !== $this->deadline && $this->now < $this->deadline + ExamClock::GRACE_SECONDS);
    }
}
