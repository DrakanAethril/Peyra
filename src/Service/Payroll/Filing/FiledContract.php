<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Shared\Money;

/**
 * An employee's contract as a filing declared it (lot 13, § 5.1), frozen: what the fiche says of it, the terms in force
 * on the pay day, where the collective agreement places it. `forfait` is the mention its payslip prints.
 */
final readonly class FiledContract
{
    public function __construct(
        public ContractType $type,
        public \DateTimeImmutable $hiredOn,
        public ?\DateTimeImmutable $endsOn,
        public ?string $fixedTermReason,
        public ?string $diploma,
        public ?string $trialPeriod,
        public string $jobTitle,
        public string $classification,
        public bool $executive,
        public WorkingTime $workingTime,
        public string $monthlyHours,
        public Money $baseSalary,
        public ?string $workingTimeModality,
        public ?string $forfait,
        public string $agreementCode,
        public ?string $conventionalStatus,
        public ?string $positioning,
        /** A seasonal contract (step 9D.4), as the fiche says it. */
        public bool $seasonal = false,
    ) {
    }

    /** @param array{agreementCode: string, conventionalStatus: ?string, positioning: ?string} $conventional where the collective agreement places the contract (DsnStatements::conventional()) */
    public static function of(Employee $employee, EmploymentTerms $terms, array $conventional, ?string $forfait): self
    {
        return new self(
            $employee->getContractType(), $employee->getHiredOn(), $employee->getContractEndsOn(), $employee->getFixedTermReason(), $employee->getDiploma(), $employee->getTrialPeriod(),
            $terms->getJobTitle(), $terms->getClassification(), $terms->isExecutive(), $terms->getWorkingTime(), $terms->getMonthlyHours(), $terms->getBaseSalary(), $terms->getWorkingTimeModality(),
            $forfait, $conventional['agreementCode'], $conventional['conventionalStatus'], $conventional['positioning'], $employee->isSeasonal(),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'hiredOn' => $this->hiredOn->format('Y-m-d'),
            'endsOn' => $this->endsOn?->format('Y-m-d'),
            'fixedTermReason' => $this->fixedTermReason,
            'diploma' => $this->diploma,
            'trialPeriod' => $this->trialPeriod,
            'jobTitle' => $this->jobTitle,
            'classification' => $this->classification,
            'executive' => $this->executive,
            'workingTime' => $this->workingTime->value,
            'monthlyHours' => $this->monthlyHours,
            'baseSalary' => $this->baseSalary->cents,
            'workingTimeModality' => $this->workingTimeModality,
            'forfait' => $this->forfait,
            'agreementCode' => $this->agreementCode,
            'conventionalStatus' => $this->conventionalStatus,
            'positioning' => $this->positioning,
            // Written only for a seasonal contract: every other filing stays as it was.
        ] + ($this->seasonal ? ['seasonal' => true] : []);
    }

    public static function read(SnapshotReader $read): self
    {
        return new self(
            ContractType::from($read->string('type')), FiledDates::of($read, 'hiredOn'), FiledDates::nullable($read, 'endsOn'), $read->nullableString('fixedTermReason'), $read->nullableString('diploma'), $read->nullableString('trialPeriod'),
            $read->string('jobTitle'), $read->string('classification'), $read->bool('executive'), WorkingTime::from($read->string('workingTime')), $read->string('monthlyHours'), $read->money('baseSalary'), $read->nullableString('workingTimeModality'),
            $read->nullableString('forfait'), $read->string('agreementCode'), $read->nullableString('conventionalStatus'), $read->nullableString('positioning'), $read->flag('seasonal'),
        );
    }
}
