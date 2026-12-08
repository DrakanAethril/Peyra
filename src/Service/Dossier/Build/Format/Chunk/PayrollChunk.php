<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Service\Dossier\Demo\DemoPayrollMissionFile;

/**
 * A chunk `paie` once read: its period, the employees hired, the later conditions, the ends of contract and the months
 * of pay, each in the shape of a payroll gesture (DemoPayrollMissionFile), played through the payroll's own doors.
 *
 * @phpstan-import-type PayrollHire from DemoPayrollMissionFile
 * @phpstan-import-type PayrollTerms from DemoPayrollMissionFile
 * @phpstan-import-type PayrollExit from DemoPayrollMissionFile
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 */
final readonly class PayrollChunk
{
    /**
     * @param list<PayrollHire>                    $hires
     * @param list<PayrollTerms>                   $terms
     * @param list<PayrollExit>                    $exits
     * @param list<PayrollMonth>                   $months
     * @param array<string, array<string, string>> $intendedFaults by month (« 2026-01 »), the mission each employee's card leaves wrong
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public array $hires,
        public array $terms,
        public array $exits,
        public array $months,
        public array $intendedFaults,
    ) {
    }
}
