<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/**
 * An exercise of the dossier as a Sage deposit reads it (DossierPlan): its bounds, whether it is
 * closed, and its periods with theirs.
 *
 * @phpstan-type PlanPeriod array{start: \DateTimeImmutable, end: \DateTimeImmutable, closed: bool}
 */
final readonly class DossierPlanExercise
{
    /** @param list<PlanPeriod> $periods in their order */
    public function __construct(
        public string $code,
        public \DateTimeImmutable $startsOn,
        public \DateTimeImmutable $endsOn,
        public bool $closed,
        public array $periods,
    ) {
    }

    public function contains(\DateTimeImmutable $day): bool
    {
        $day = $day->format('Y-m-d');

        return $day >= $this->startsOn->format('Y-m-d') && $day <= $this->endsOn->format('Y-m-d');
    }
}
