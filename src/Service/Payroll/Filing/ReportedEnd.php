<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;

/** An end of contract in force on the social portal (lot 13, § 2.2): what the DSN of its month repeats, frozen there with the number of the filing. */
final readonly class ReportedEnd
{
    public function __construct(public string $employee, public string $name, public string $number, public FiledEnd $end)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['employee' => $this->employee, 'name' => $this->name, 'number' => $this->number, 'end' => $this->end->toArray()];
    }

    public static function read(SnapshotReader $read): self
    {
        return new self($read->string('employee'), $read->string('name'), $read->string('number'), FiledEnd::read($read->map('end')));
    }
}
