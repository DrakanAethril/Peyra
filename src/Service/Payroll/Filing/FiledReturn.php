<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;

/** A return before the end planned of a sick leave (lot 13, § 2.2): the leave as reported, the number it was reported under, and the first day worked again. */
final readonly class FiledReturn extends FiledEvent
{
    public function __construct(FiledEmployer $employer, FiledPerson $person, public string $leaveNumber, public FiledLeave $leave, public \DateTimeImmutable $returnOn)
    {
        parent::__construct($employer, $person);
    }

    public function happenedOn(): \DateTimeImmutable
    {
        return $this->returnOn;
    }

    public function knownOn(): \DateTimeImmutable
    {
        return $this->returnOn;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...$this->head(), 'leaveNumber' => $this->leaveNumber, 'leave' => $this->leave->toArray(), 'returnOn' => $this->returnOn->format('Y-m-d')];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $read = new SnapshotReader($data);

        return new self(FiledEmployer::read($read->map('employer')), FiledPerson::readPerson(self::part($data, 'person')), $read->string('leaveNumber'), FiledLeave::read($read->map('leave')), FiledDates::of($read, 'returnOn'));
    }
}
