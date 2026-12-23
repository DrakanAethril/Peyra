<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\PayrollBase;
use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Shared\Money;

/**
 * A line of gross pay or of an item not subject, as a month of the contract paid it (lot 13, § 5.1), frozen: its rubrique,
 * what it stood on - null when the plan no longer has the rubrique -, the quantity printed, the amount (negative for what
 * comes off) and whether it is part of the gross pay.
 */
final readonly class FiledRow
{
    public function __construct(public string $code, public string $label, public ?PayrollBase $base, public ?string $quantity, public Money $amount, public bool $gross)
    {
    }

    /**
     * A sum of the end of the contract, apart from the salaries (lot 13, § 2.3): compensatory paid leave, end-of-contract
     * indemnity, indemnity of rupture. A notice waived and paid stays in the salaries, and so does the holiday bonus.
     */
    public function isRuptureSum(): bool
    {
        return null !== $this->base && $this->amount->isPositive()
            && (\in_array($this->base, [PayrollBase::LeaveCompensation, PayrollBase::FixedTermEnd], true) || $this->base->isSeveranceGross() || $this->base->isSeveranceExempt());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['code' => $this->code, 'label' => $this->label, 'base' => $this->base?->value, 'quantity' => $this->quantity, 'amount' => $this->amount->cents, 'gross' => $this->gross];
    }

    public static function read(SnapshotReader $read): self
    {
        $base = $read->nullableString('base');

        return new self($read->string('code'), $read->string('label'), null === $base ? null : PayrollBase::from($base), $read->nullableString('quantity'), $read->money('amount'), $read->bool('gross'));
    }
}
