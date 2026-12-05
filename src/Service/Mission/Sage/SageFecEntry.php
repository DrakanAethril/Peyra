<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Service\Shared\Money;

/**
 * One entry of a Sage export (step 8.1): a journal and an EcritureNum - or, when the export was
 * read regrouped, a journal, a day and a PieceRef -, with its lines in the file's order. Nothing
 * says it is balanced: an entry that is not is set aside by the deposit (step 8.2), never mended.
 */
final readonly class SageFecEntry
{
    /**
     * @param list<SageFecLine> $lines
     */
    public function __construct(
        public string $journal,
        public string $journalLabel,
        /** EcritureNum of its first line. */
        public string $number,
        public \DateTimeImmutable $date,
        public string $piece,
        /** EcritureLib of its first line. */
        public string $label,
        /** The line of the file it starts on. */
        public int $line,
        public array $lines,
    ) {
    }

    public function debit(): Money
    {
        return Money::sum(array_map(static fn (SageFecLine $line): Money => $line->debit, $this->lines));
    }

    public function credit(): Money
    {
        return Money::sum(array_map(static fn (SageFecLine $line): Money => $line->credit, $this->lines));
    }

    public function isBalanced(): bool
    {
        return $this->debit()->equals($this->credit());
    }
}
