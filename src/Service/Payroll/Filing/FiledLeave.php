<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;

/**
 * A sick leave as it was reported (lot 13, § 2.2), frozen: its first day, the last day worked before it - and whether the
 * employee worked on that first day -, the last day prescribed and the day the notice reached the employer.
 */
final readonly class FiledLeave
{
    public function __construct(
        public \DateTimeImmutable $firstDay,
        public \DateTimeImmutable $lastWorkedOn,
        public bool $workedOnFirstDay,
        public \DateTimeImmutable $expectedEnd,
        public \DateTimeImmutable $noticedOn,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'firstDay' => $this->firstDay->format('Y-m-d'),
            'lastWorkedOn' => $this->lastWorkedOn->format('Y-m-d'),
            'workedOnFirstDay' => $this->workedOnFirstDay,
            'expectedEnd' => $this->expectedEnd->format('Y-m-d'),
            'noticedOn' => $this->noticedOn->format('Y-m-d'),
        ];
    }

    public static function read(SnapshotReader $read): self
    {
        return new self(FiledDates::of($read, 'firstDay'), FiledDates::of($read, 'lastWorkedOn'), $read->bool('workedOnFirstDay'), FiledDates::of($read, 'expectedEnd'), FiledDates::of($read, 'noticedOn'));
    }
}
