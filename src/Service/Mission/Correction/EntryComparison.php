<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\GapType;

/** What EntryComparator found: each expected entry's match, and every gap, in the answer key's order. */
final readonly class EntryComparison
{
    /**
     * @param list<EntryMatch> $matches
     * @param list<Gap>        $gaps
     * @param int              $expectedCount how many entries the answer key expects
     */
    public function __construct(
        public array $matches,
        public array $gaps,
        public int $expectedCount,
    ) {
    }

    /** @return list<Gap> the gaps of one expected entry */
    public function gapsOf(int $entry): array
    {
        return array_values(array_filter($this->gaps, static fn (Gap $gap): bool => $gap->entry === $entry));
    }

    /** The expected entries the student wrote without a gap (« Écritures conformes »). */
    public function conformingCount(): int
    {
        $count = 0;
        foreach ($this->matches as $match) {
            if ([] === $this->gapsOf($match->entry)) {
                ++$count;
            }
        }

        return $count;
    }

    /** @return list<Gap> the student's entries no expected entry accounts for */
    public function extraEntries(): array
    {
        return array_values(array_filter($this->gaps, static fn (Gap $gap): bool => GapType::ExtraEntry === $gap->type));
    }
}
