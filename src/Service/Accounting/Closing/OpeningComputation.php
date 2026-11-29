<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Shared\Money;

/**
 * The opening balance of the next exercise, computed from the closed one (OpeningEntries): its lines,
 * the result carried to 120000 or 129000 (positive: a profit), and what classes 1 to 7 leave out (the
 * other classes' net, zero in a sound dossier), and the letters some lines carry into the next exercise
 * (by index in `lines`: a group the next exercise already shares).
 */
final readonly class OpeningComputation
{
    /**
     * @param list<EntryLineDraft> $lines
     * @param array<int, string>   $letters
     */
    public function __construct(
        public array $lines,
        public Money $result,
        public Money $leftOut,
        public array $letters = [],
    ) {
    }

    public function debit(): Money
    {
        return Money::sum(array_map(static fn (EntryLineDraft $line): Money => $line->debit, $this->lines));
    }

    public function credit(): Money
    {
        return Money::sum(array_map(static fn (EntryLineDraft $line): Money => $line->credit, $this->lines));
    }

    /** An entry is balanced or does not exist: false when classes 0, 8 or 9 hold a balance. */
    public function isBalanced(): bool
    {
        return $this->debit()->equals($this->credit());
    }
}
