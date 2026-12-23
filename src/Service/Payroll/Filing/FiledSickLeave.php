<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;

/** A sick leave reported (lot 13, § 2.2): the only kind Peyra pays, without subrogation - the DSN's « 01 » and « 02 ». */
final readonly class FiledSickLeave extends FiledEvent
{
    public function __construct(FiledEmployer $employer, FiledPerson $person, public FiledLeave $leave)
    {
        parent::__construct($employer, $person);
    }

    public function happenedOn(): \DateTimeImmutable
    {
        return $this->leave->firstDay;
    }

    public function knownOn(): \DateTimeImmutable
    {
        return $this->leave->noticedOn;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...$this->head(), 'leave' => $this->leave->toArray()];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $read = new SnapshotReader($data);

        return new self(FiledEmployer::read($read->map('employer')), FiledPerson::readPerson(self::part($data, 'person')), FiledLeave::read($read->map('leave')));
    }
}
