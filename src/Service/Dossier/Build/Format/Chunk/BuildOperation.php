<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Enum\Dossier\BuildOperationKind;
use App\Service\Dossier\Build\Format\BuildRecord;

/** One operation of a chunk `operations`: its nature, its day, its reference in the construction, and its facts. */
final readonly class BuildOperation
{
    public function __construct(
        public BuildOperationKind $kind,
        public \DateTimeImmutable $date,
        public ?string $ref,
        public BuildRecord $facts,
    ) {
    }
}
