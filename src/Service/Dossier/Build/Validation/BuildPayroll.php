<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Shared\Money;

/**
 * What the payroll of a construction leaves once played in memory (BuildPayrollRules, family 6): the chunk's first fault
 * of the family, the social debts the opening derives from the last month of pay before the open exercise, the payslips
 * of the chunk under validation, and the net to pay of every payslip of the construction (what a `{{net:…}}` marker
 * cites).
 */
final readonly class BuildPayroll
{
    /**
     * @param list<array{account: string, label: string, credit: Money}>                            $openingDebts
     * @param list<array{path: string, month: string, number: string, name: string, gross: Money, netPay: Money}> $payslips
     * @param array<array-key, Money>                                                                $nets         by « matricule|AAAA-MM »
     */
    public function __construct(
        public ?BuildFault $fault = null,
        public array $openingDebts = [],
        public array $payslips = [],
        public array $nets = [],
    ) {
    }
}
