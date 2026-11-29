<?php

declare(strict_types=1);

namespace App\Service\Accounting\Control;

/** A control run (step 5.7): its key and what it found; none is a control passed. */
final readonly class ControlResult
{
    /** @param list<Anomaly> $anomalies */
    public function __construct(
        public ControlKey $key,
        public array $anomalies,
    ) {
    }

    public function isPassed(): bool
    {
        return [] === $this->anomalies;
    }
}
