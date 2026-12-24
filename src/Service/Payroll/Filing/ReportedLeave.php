<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;

/**
 * A sick leave in force on the social portal with the return reported since, if any (lot 13, § 2.2): what the DSN of
 * each month it touches repeats, frozen there with the numbers of both filings.
 */
final readonly class ReportedLeave
{
    public function __construct(
        public string $employee,
        public string $name,
        public string $number,
        public FiledLeave $leave,
        public ?string $returnNumber = null,
        public ?\DateTimeImmutable $returnOn = null,
    ) {
    }

    /** The first day not worked: the day after the first when the employee worked on it. */
    public function absentFrom(): \DateTimeImmutable
    {
        return $this->leave->workedOnFirstDay ? $this->leave->firstDay->modify('+1 day') : $this->leave->firstDay;
    }

    /** The last day of the leave as it stands: the eve of the return reported, else the end planned. */
    public function lastDay(): \DateTimeImmutable
    {
        return $this->returnOn?->modify('-1 day') ?? $this->leave->expectedEnd;
    }

    public function touches(\DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        return $this->absentFrom() <= $to && $this->lastDay() >= $from;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['employee' => $this->employee, 'name' => $this->name, 'number' => $this->number, 'leave' => $this->leave->toArray(), 'returnNumber' => $this->returnNumber, 'returnOn' => $this->returnOn?->format('Y-m-d')];
    }

    public static function read(SnapshotReader $read): self
    {
        return new self($read->string('employee'), $read->string('name'), $read->string('number'), FiledLeave::read($read->map('leave')), $read->nullableString('returnNumber'), FiledDates::nullable($read, 'returnOn'));
    }
}
