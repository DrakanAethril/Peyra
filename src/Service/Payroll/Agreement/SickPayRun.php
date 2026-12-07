<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/** Consecutive days of an arrest paid by the same right: one line of the proposal (days, rate, origin). */
final readonly class SickPayRun
{
    public function __construct(
        public SickPayRight $right,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public int $days,
    ) {
    }
}
