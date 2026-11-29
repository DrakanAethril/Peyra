<?php

declare(strict_types=1);

namespace App\Service\Accounting\Control;

use App\Entity\Dossier\Exercise;

/** The controls run over a dossier (step 5.7): the exercise read up to the dossier's date, and each control's result in ControlKey's order. */
final readonly class CoherenceReport
{
    /** @param list<ControlResult> $results */
    public function __construct(
        public ?string $unavailable,
        public ?Exercise $exercise = null,
        public ?\DateTimeImmutable $at = null,
        public array $results = [],
    ) {
    }

    public function isAvailable(): bool
    {
        return null === $this->unavailable;
    }

    public function anomalyCount(): int
    {
        return array_sum(array_map(static fn (ControlResult $result): int => \count($result->anomalies), $this->results));
    }
}
