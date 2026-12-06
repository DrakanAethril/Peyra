<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Mission\SageCodeKind;

/** The board of a mission's correspondences (SageCorrespondenceBoard). */
final readonly class SageCorrespondenceReading
{
    /**
     * @param list<SageCorrespondenceLine> $lines
     * @param int                          $stale how many deposits would read otherwise if made again today
     */
    public function __construct(public array $lines, public int $stale)
    {
    }

    /** @return list<SageCorrespondenceLine> */
    public function of(SageCodeKind $kind): array
    {
        return array_values(array_filter($this->lines, static fn (SageCorrespondenceLine $line): bool => $line->kind === $kind));
    }
}
