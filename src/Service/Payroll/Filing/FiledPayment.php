<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Shared\Money;

/**
 * A payment that leaves at the due date with a filing (lot 13, § 2.1), frozen: to the body of that rank among the
 * content's bodies, null for the withholding tax, which goes to the tax office.
 */
final readonly class FiledPayment
{
    public function __construct(public string $label, public Money $amount, public ?int $body)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['label' => $this->label, 'amount' => $this->amount->cents, 'body' => $this->body];
    }

    public static function read(SnapshotReader $read): self
    {
        $body = $read->nullableInt('body');

        return new self($read->string('label'), $read->money('amount'), $body);
    }
}
