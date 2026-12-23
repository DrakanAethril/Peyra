<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\Employee;
use App\Enum\Payroll\Sex;
use App\Service\Payroll\Payslip\SnapshotReader;

/**
 * An employee as a filing declared them (lot 13, § 5.1), frozen: the civil status and the address of the fiche that day
 * - which stays open to changes afterwards -, the contract, the exit when it falls in the month, the payslip. Known by
 * their matricule, never by a database id: a copy of the dossier takes the content as it is.
 */
final readonly class FiledIndividual
{
    public function __construct(
        public string $number,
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
        public FiledContract $contract,
        public ?FiledExit $exit,
        public FiledPay $pay,
    ) {
    }

    public static function of(Employee $employee, FiledContract $contract, ?FiledExit $exit, FiledPay $pay): self
    {
        return new self(
            $employee->getRegistrationNumber(), $employee->getLastName(), $employee->getFirstName(), $employee->getSex(), $employee->getBirthDate(), $employee->getBirthPlace(), $employee->getNationality(),
            $employee->getNir(), $employee->getStreet(), $employee->getPostalCode(), $employee->getCity(), $contract, $exit, $pay,
        );
    }

    public function name(): string
    {
        return $this->lastName.' '.$this->firstName;
    }

    /** @return array<string, mixed> what the fiche says: everything but the pay */
    public function sheet(): array
    {
        return array_diff_key($this->toArray(), ['pay' => null]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'number' => $this->number,
            'lastName' => $this->lastName,
            'firstName' => $this->firstName,
            'sex' => $this->sex->value,
            'birthDate' => $this->birthDate->format('Y-m-d'),
            'birthPlace' => $this->birthPlace,
            'nationality' => $this->nationality,
            'nir' => $this->nir,
            'street' => $this->street,
            'postalCode' => $this->postalCode,
            'city' => $this->city,
            'contract' => $this->contract->toArray(),
            'exit' => $this->exit?->toArray(),
            'pay' => $this->pay->toArray(),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $read = new SnapshotReader($data);
        $exit = $read->nullableMap('exit');

        return new self(
            $read->string('number'), $read->string('lastName'), $read->string('firstName'), Sex::from($read->string('sex')), FiledDates::of($read, 'birthDate'), $read->nullableString('birthPlace'), $read->string('nationality'),
            $read->nullableString('nir'), $read->nullableString('street'), $read->nullableString('postalCode'), $read->nullableString('city'),
            FiledContract::read($read->map('contract')), null === $exit ? null : FiledExit::read($exit), FiledPay::fromArray(\is_array($data['pay'] ?? null) ? $data['pay'] : []),
        );
    }
}
