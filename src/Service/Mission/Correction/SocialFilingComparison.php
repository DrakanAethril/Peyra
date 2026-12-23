<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * A student's social filings compared with the answer key (lot 13, § 5.4): the gaps, how many DSNs and how many events the
 * answer key expected - each conforming when no gap counts against it -, and what is told without counting: the filings
 * the answer key did not hold, and the rejected ones, which take nothing away.
 */
final readonly class SocialFilingComparison
{
    /**
     * @param list<SocialFilingGap>                         $gaps
     * @param list<array{number: string, subject: string}> $extra    accepted, that the answer key does not hold
     * @param list<array{number: string, subject: string}> $rejected
     */
    public function __construct(
        public array $gaps,
        public int $expectedMonthly,
        public int $expectedEvents,
        public array $extra,
        public array $rejected,
    ) {
    }

    public function expectedCount(): int
    {
        return $this->expectedMonthly + $this->expectedEvents;
    }

    public function conformingCount(): int
    {
        return $this->conformingMonthly() + $this->conformingEvents();
    }

    public function conformingMonthly(): int
    {
        return $this->expectedMonthly - $this->faulty(false);
    }

    public function conformingEvents(): int
    {
        return $this->expectedEvents - $this->faulty(true);
    }

    private function faulty(bool $events): int
    {
        return \count(array_unique(array_map(static fn (SocialFilingGap $gap): int => $gap->unit, array_filter($this->gaps, static fn (SocialFilingGap $gap): bool => $gap->event === $events))));
    }
}
