<?php

declare(strict_types=1);

namespace App\Service\Shared\Changelog;

/** One production release: its version (the date it went live), a summary and its lines. */
final readonly class Release
{
    /** @param list<ReleaseEntry> $entries */
    public function __construct(
        public string $version,
        public \DateTimeImmutable $date,
        public string $summary,
        public array $entries,
    ) {
    }
}
