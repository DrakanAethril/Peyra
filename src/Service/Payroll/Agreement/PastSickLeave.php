<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

use App\Enum\Payroll\SickLeaveNature;
use App\Service\Payroll\Agreement\Clause\SickPayClause;

/**
 * An arrest as one validated payslip carried it (step 9A.9a): its first and last day, the month that payslip paid, and
 * what the two regimes were on that payslip's day - the law's terms, the agreement's clause, the employee's category.
 */
final readonly class PastSickLeave
{
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        /** The first day of the month the payslip paid: only the arrest's days in it were indemnified by that payslip. */
        public \DateTimeImmutable $month,
        public LegalSickPayTerms $legal,
        public ?SickPayClause $clause,
        public ?string $category,
        public SickLeaveNature $nature = SickLeaveNature::Illness,
    ) {
    }
}
