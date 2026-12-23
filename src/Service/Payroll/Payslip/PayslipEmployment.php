<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Entity\Payroll\EmploymentTerms;
use App\Entity\Payroll\MonthlyPayslip;

/**
 * The employment a payslip prints in its header: the job, the status and the classification (R3243-1 of the code du
 * travail). Frozen with the payslip at its validation (step 12.2), so that correcting the fiche moves no validated
 * payslip; one validated before then kept none, and still reads the fiche.
 */
final readonly class PayslipEmployment
{
    public function __construct(
        public string $jobTitle,
        public string $statusLabel,
        public string $classification,
    ) {
    }

    public static function ofTerms(EmploymentTerms $terms): self
    {
        return new self($terms->getJobTitle(), $terms->getStatusLabel(), $terms->getClassification());
    }

    public static function of(MonthlyPayslip $payslip): self
    {
        $frozen = $payslip->isValidated() ? PayslipSnapshot::employmentOf($payslip->getFrozen() ?? []) : null;

        return $frozen ?? self::ofTerms($payslip->getEmployee()->termsAt(PayslipBook::payDay($payslip->getMonth())));
    }
}
