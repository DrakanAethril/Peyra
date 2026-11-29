<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Service\Shared\Money;

/** A movement of a section in the analytic ledger: a share of an entry line, or an analytic operation. */
final readonly class AnalyticLedgerRow
{
    public function __construct(
        public \DateTimeImmutable $date,
        /** « ACH · FA-2601-0012 », or the operation's kind. */
        public string $reference,
        /** The entry's id, to open it; null for an analytic operation. */
        public ?int $entry,
        public ?string $account,
        public string $label,
        /** « 80 % » of the line, or empty. */
        public string $rate,
        public Money $debit,
        public Money $credit,
        public Money $balance,
    ) {
    }
}
