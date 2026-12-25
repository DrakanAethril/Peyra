<?php

declare(strict_types=1);

namespace App\Service\Payroll\Employee;

use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Service\Shared\Money;

/** An employee once EmployeeRules accepted them: typed, normalised, what EmployeeSheet writes. */
final readonly class EmployeeFields
{
    public function __construct(
        public string $registrationNumber,
        public string $lastName,
        public string $firstName,
        public Sex $sex,
        public \DateTimeImmutable $birthDate,
        public ?string $birthPlace,
        public string $nationality,
        public ?string $nir,
        public ?string $street,
        public ?string $postalCode,
        public ?string $city,
        public ?string $withholdingRate,
        public ContractType $contractType,
        public \DateTimeImmutable $hiredOn,
        public ?string $hireTime,
        public ?string $trialPeriod,
        public ?\DateTimeImmutable $contractEndsOn,
        public ?string $fixedTermReason,
        public ?string $diploma,
        public ?string $trainingCentre,
        public \DateTimeImmutable $termsFrom,
        public string $jobTitle,
        public string $classification,
        public bool $executive,
        public WorkingTime $workingTime,
        public string $monthlyHours,
        public Money $baseSalary,
        public ?string $agreementLevel = null,
        public ?string $workingTimeModality = null,
        /** A seasonal contract's months worked before under others (Employee::$seasonMonthsBefore); null: not seasonal. */
        public ?int $seasonMonthsBefore = null,
        /** The days a year of a forfait in days; null: a contract in hours. */
        public ?int $forfaitDays = null,
        /** The first term, or the minimum period, of a fixed-term contract when it is not its end (Employee::$contractInitialTerm). */
        public ?\DateTimeImmutable $contractInitialTerm = null,
    ) {
    }
}
