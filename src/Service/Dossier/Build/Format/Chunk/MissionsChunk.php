<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

/** A chunk `missions` once read. */
final readonly class MissionsChunk
{
    /** @param list<BuildMission> $missions */
    public function __construct(public array $missions)
    {
    }
}
