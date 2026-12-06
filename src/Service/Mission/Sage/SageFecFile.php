<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * A Sage export read whole (step 8.1): its entries in the file's order, and what the deposit's
 * report says about its form - separator, character set, zones ignored, regrouping.
 */
final readonly class SageFecFile
{
    /**
     * @param list<SageFecEntry> $entries
     * @param list<string>       $ignoredZones the zones of the first line beyond the eighteen, as named there
     */
    public function __construct(
        public array $entries,
        /** Whether the entries are the regrouping by journal, day and PieceRef (SageFecReading). */
        public bool $regrouped,
        public \DateTimeImmutable $firstDay,
        public \DateTimeImmutable $lastDay,
        /** "\t", « | » or « ; ». */
        public string $separator,
        /** « UTF-8 » or « Windows-1252 ». */
        public string $encoding,
        public array $ignoredZones,
    ) {
    }

    /** The lines read, zero lines left out. */
    public function lineCount(): int
    {
        return array_sum(array_map(static fn (SageFecEntry $entry): int => \count($entry->lines), $this->entries));
    }

    /** « tabulation », « | » or « ; », for the report. */
    public function separatorLabel(): string
    {
        return "\t" === $this->separator ? 'tabulation' : $this->separator;
    }
}
