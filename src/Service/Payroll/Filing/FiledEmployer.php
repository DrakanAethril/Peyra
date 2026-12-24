<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Dossier\Company;
use App\Entity\Payroll\PayrollEstablishment;
use App\Service\Payroll\Payslip\SnapshotReader;

/** The company and its payroll establishment as a filing declared them (lot 13, § 5.1), frozen; `agreementCode` is the IDCC, « 9999 » without one. */
final readonly class FiledEmployer
{
    public function __construct(
        public string $name,
        public string $siret,
        public ?string $nafCode,
        public string $street,
        public ?string $street2,
        public string $postalCode,
        public string $city,
        public ?string $headcount,
        public ?string $workAccidentRate,
        public ?string $mobilityRate,
        public ?string $monthlyHours,
        public string $agreementCode,
        /** The month of the legal duration, where the establishment's collective time is longer (step 9D.2); frozen only then. */
        public ?string $legalHours = null,
    ) {
    }

    public static function of(Company $company, ?PayrollEstablishment $establishment, string $agreementCode, ?string $legalHours = null): self
    {
        return new self(
            $company->getDenomination(), $company->getSiret(), $company->getNafCode(), $company->getStreet(), $company->getStreet2(), $company->getPostalCode(), $company->getCity(),
            $establishment?->getHeadcount(), $establishment?->getWorkAccidentRate(), $establishment?->getMobilityRate(), $establishment?->getMonthlyHours(), $agreementCode, $legalHours,
        );
    }

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        $fields = get_object_vars($this);
        if (null === $this->legalHours) {
            unset($fields['legalHours']);
        }

        return $fields;
    }

    public static function read(SnapshotReader $read): self
    {
        return new self(
            $read->string('name'), $read->string('siret'), $read->nullableString('nafCode'), $read->string('street'), $read->nullableString('street2'), $read->string('postalCode'), $read->string('city'),
            $read->nullableString('headcount'), $read->nullableString('workAccidentRate'), $read->nullableString('mobilityRate'), $read->nullableString('monthlyHours'), $read->string('agreementCode'), $read->nullableString('legalHours'),
        );
    }
}
