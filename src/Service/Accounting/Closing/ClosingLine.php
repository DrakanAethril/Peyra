<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Service\Shared\Money;

/**
 * A validated line of the exercise being closed, as the opening balance reads it (step 3.8): its
 * account, whether that account is lettrable, its third party's code (empty without one), its letter,
 * its amounts, its due date, and the entry's pièce and label - what an open item carries into the next
 * exercise.
 */
final readonly class ClosingLine
{
    public function __construct(
        public string $account,
        public bool $lettrable,
        public string $thirdParty,
        public ?string $letter,
        public Money $debit,
        public Money $credit,
        public ?\DateTimeImmutable $dueDate,
        public string $document,
        public string $label,
    ) {
    }

    /** The account's class, its first digit. */
    public function classDigit(): int
    {
        return (int) substr($this->account, 0, 1);
    }

    /** Debit minus credit. */
    public function balance(): Money
    {
        return $this->debit->minus($this->credit);
    }
}
