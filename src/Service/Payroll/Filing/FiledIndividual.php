<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

/** An employee the DSN of a month declares (lot 13, § 5.1), frozen: the person, the exit when it falls in the month, and the payslip. */
final readonly class FiledIndividual extends FiledPerson
{
    public function __construct(FiledPerson $person, public FiledPay $pay)
    {
        parent::__construct(
            $person->number, $person->lastName, $person->firstName, $person->sex, $person->birthDate, $person->birthPlace, $person->nationality,
            $person->nir, $person->street, $person->postalCode, $person->city, $person->contract, $person->exit,
        );
    }

    /** @return array<string, mixed> what the fiche says: everything but the pay */
    public function sheet(): array
    {
        return parent::toArray();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...parent::toArray(), 'pay' => $this->pay->toArray()];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(FiledPerson::readPerson($data), FiledPay::fromArray(\is_array($data['pay'] ?? null) ? $data['pay'] : []));
    }
}
