<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format\Chunk;

use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Demo\DemoEmployeeFile;
use App\Service\Dossier\Demo\DemoFixedAssetFile;
use App\Service\Dossier\Demo\DemoPayrollFile;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;

/**
 * A chunk `ouverture` once read (conception § 17.3.3): the income statement of N-1, the fiches the opening derives its
 * accounts from (fixed assets, loans, stock, open invoices), the subscriptions, the payroll's settings, its employees and
 * the months of pay before the dossier, and the balance of the other accounts with its balancing account.
 *
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 */
final readonly class OpeningChunk
{
    /**
     * @param list<BuildRecord>                    $loans
     * @param list<BuildRecord>                    $stock
     * @param list<BuildRecord>                    $openInvoices
     * @param list<BuildRecord>                    $subscriptions
     * @param list<PayrollMonth>                   $payrollMonths
     * @param array<string, array<string, string>> $intendedFaults by month (« 2025-12 »), the mission each employee's card leaves wrong
     */
    public function __construct(
        public BuildRecord $previousExercise,
        public DemoFixedAssetFile $fixedAssets,
        public array $loans,
        public array $stock,
        public array $openInvoices,
        public array $subscriptions,
        public ?DemoPayrollFile $payroll,
        public DemoEmployeeFile $employees,
        public array $payrollMonths,
        public array $intendedFaults,
        public BuildRecord $opening,
    ) {
    }
}
