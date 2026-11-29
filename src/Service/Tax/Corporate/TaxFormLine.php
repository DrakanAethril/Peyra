<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

/**
 * A line of a 2058 form as the millésime writes it (fiscal.corporate_tax.form_2058a / form_2058c): its
 * case, its label and, when Peyra reads it in the books, how (`books`: profit, loss, debit_balance,
 * debit_movements, credit_movements) and on which accounts (prefixes of the dossier's numbers); a
 * sub-total names the lines it adds (`sum`). A line with neither is typed by the person, with its
 * justification.
 */
final readonly class TaxFormLine
{
    /**
     * @param list<string> $accounts
     * @param list<string> $sum
     */
    public function __construct(
        public string $code,
        public string $label,
        public ?string $books = null,
        public array $accounts = [],
        public array $sum = [],
    ) {
    }

    public function isSubtotal(): bool
    {
        return [] !== $this->sum;
    }

    public function isReadFromBooks(): bool
    {
        return null !== $this->books;
    }

    /** A line the person types: neither a sub-total nor read in the books at every level. */
    public function isEntered(): bool
    {
        return !$this->isSubtotal();
    }
}
