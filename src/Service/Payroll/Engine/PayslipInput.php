<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Service\Payroll\Agreement\AgreementAnnualBonus;
use App\Service\Payroll\Agreement\AgreementTerms;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Regulatory\RegulatorySnapshot;

/**
 * Everything one payslip is calculated from (lot 4, step 4.3), and nothing else: the employee on
 * the day, the elements of the month, the regulatory values in force on the payslip's day, the
 * dossier's plan de paie and its establishment, and the employee's cumulative figures of the calendar
 * year before this payslip (the progressive regularisation, step 4.3c), and what was changed by hand on it (step 4.4b). The engine reads neither the database nor the clock.
 * Step 9A.6: the clauses of the collective agreement the dossier applies, in force on the payslip's day, and the
 * employee's level in its grid - both null without an agreement, and the conventional rubriques then pay nothing.
 */
final readonly class PayslipInput
{
    /** @param list<PayrollItemSpec> $plan */
    public function __construct(
        public PayslipEmployee $employee,
        public PayslipVariables $variables,
        public RegulatorySnapshot $regulatory,
        public array $plan,
        public PayslipEstablishment $establishment,
        public PayslipYearToDate $yearToDate = new PayslipYearToDate(),
        public PayslipAdjustments $adjustments = new PayslipAdjustments(),
        public ?AgreementTerms $agreement = null,
        public ?string $agreementLevel = null,
        /** The category of that level (step 9A.9a: the conventional sick pay is by category). */
        public ?string $agreementCategory = null,
        /** The code of the terms' modality of the working time (step 9C.1), one of the clause `working_time_forfaits`. */
        public ?string $workingTimeModality = null,
        /** What the agreement's annual bonus stands on this month (step 9E.3); null: none is due on this payslip. */
        public ?AgreementAnnualBonus $annualBonus = null,
    ) {
    }

    public function withEmployee(PayslipEmployee $employee): self
    {
        return clone($this, ['employee' => $employee]);
    }
}
