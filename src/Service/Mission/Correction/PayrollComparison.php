<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

/**
 * A student's payroll compared with the answer key (lot 9, step 9A.12): the gaps, and how many points the answer key
 * carried - a level, a trial period, a notice, an indemnity of an employee it changed. A point is conforming when no
 * gap is on it; an employee missing from the copy leaves every point of theirs unmet.
 */
final readonly class PayrollComparison
{
    /** @param list<PayrollGap> $gaps */
    public function __construct(
        public array $gaps,
        public int $expectedCount,
        public int $conformingCount,
    ) {
    }
}
