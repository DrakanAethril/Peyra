<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\PayrollBodyKind;
use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Shared\Money;

/** What a filing declared to one body (lot 13, § 5.1), frozen: which one - kind null for contributions no body takes - and the two shares. */
final readonly class FiledBody
{
    public function __construct(public ?PayrollBodyKind $kind, public string $name, public string $reference, public Money $employee, public Money $employer)
    {
    }

    public function total(): Money
    {
        return $this->employee->plus($this->employer);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['kind' => $this->kind?->value, 'name' => $this->name, 'reference' => $this->reference, 'employee' => $this->employee->cents, 'employer' => $this->employer->cents];
    }

    public static function read(SnapshotReader $read): self
    {
        $kind = $read->nullableString('kind');

        return new self(null === $kind ? null : PayrollBodyKind::from($kind), $read->string('name'), $read->string('reference'), $read->money('employee'), $read->money('employer'));
    }
}
