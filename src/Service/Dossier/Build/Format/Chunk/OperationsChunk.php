<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

/** A chunk `operations` once read: its period (a month advised, three at most) and its operations, in their order. */
final readonly class OperationsChunk
{
    /** @param list<BuildOperation> $operations */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public array $operations,
    ) {
    }
}
