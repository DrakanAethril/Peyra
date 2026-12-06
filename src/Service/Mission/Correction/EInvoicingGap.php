<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\EInvoicingGapType;

/**
 * One gap of a student's electronic invoicing against the answer key (lot 6, step 6.3j2): its type, the thing it
 * is on - an invoice « FV-2026-0257 · C0019 », an e-reporting period « Transactions du 01/12/2026 au 10/12/2026 » -,
 * the line of that period when it is on one, what was expected and what was found, already in words. `unit` names
 * the expected thing it counts against (an invoice, a received invoice, a period), null for what the answer key
 * did not hold (an invoice deposited beyond it).
 */
final readonly class EInvoicingGap
{
    public function __construct(
        public EInvoicingGapType $type,
        public ?string $unit,
        public string $subject,
        public ?string $line = null,
        public ?string $expected = null,
        public ?string $found = null,
    ) {
    }

    /** What makes two students' gaps the same error (« Même écart chez 3 autres »). */
    public function signature(): string
    {
        return implode('|', ['einvoicing', $this->type->value, $this->subject, $this->line ?? '', $this->expected ?? '', $this->found ?? '']);
    }
}
