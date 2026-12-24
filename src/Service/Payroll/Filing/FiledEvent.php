<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

/**
 * All an event reported on the social portal says (lot 13, §§ 2.2 and 5.1), pure and frozen on its SocialFiling: the
 * employer, the employee, and what its nature adds (FiledSickLeave, FiledReturn, FiledContractEnd). Matricules and
 * numbers, never a database id.
 */
abstract readonly class FiledEvent
{
    public function __construct(public FiledEmployer $employer, public FiledPerson $person)
    {
    }

    /** The day of the event: its month is the filing's. */
    abstract public function happenedOn(): \DateTimeImmutable;

    /** The day the employer knew of it: the delay counts from the day after. */
    abstract public function knownOn(): \DateTimeImmutable;

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    /** @return array{employer: array<string, mixed>, person: array<string, mixed>} */
    protected function head(): array
    {
        return ['employer' => $this->employer->toArray(), 'person' => $this->person->toArray()];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed> the part of the content under that key, empty when it holds none
     */
    protected static function part(array $data, string $key): array
    {
        return \is_array($data[$key] ?? null) ? $data[$key] : [];
    }
}
