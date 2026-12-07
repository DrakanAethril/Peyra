<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/**
 * The days already indemnified over the twelve rolling months before an arrest, per regime and per period (the
 * first, then the second): what the payslips validated before it paid (D1226-4; the clause's twelve months). Each
 * regime keeps its own (conception § 16.3, « chacun avec … ses compteurs »).
 */
final readonly class SickPayCounters
{
    /**
     * @param list<int> $legal     days of the legal regime's first and second periods
     * @param list<int> $agreement days of the agreement's periods, in their order
     */
    public function __construct(public array $legal = [], public array $agreement = [])
    {
        foreach ([...$legal, ...$agreement] as $days) {
            if ($days < 0) {
                throw new \InvalidArgumentException('A counter of days is never negative.');
            }
        }
    }

    public static function none(): self
    {
        return new self();
    }
}
