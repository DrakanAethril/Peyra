<?php

declare(strict_types=1);

namespace App\Service\Dossier\Distribution;

use App\Entity\Dossier\DistributionCopy;

/**
 * A copy of a distribution was made or stopped (DistributionRunner): whoever cares about one copy - an
 * exam's journal - listens, without the distribution knowing them.
 */
final readonly class DistributionCopyFinished
{
    public function __construct(
        public DistributionCopy $copy,
        public \DateTimeImmutable $at,
    ) {
    }
}
