<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/**
 * A term of an intermediate balance: lines of the income statement, accounts in their natural sign
 * (but those of `except`), or an earlier balance - added, or subtracted when `sign` is -1.
 */
final readonly class IntermediateTerm
{
    /**
     * @param list<string> $lines
     * @param list<string> $accounts
     * @param list<string> $except
     */
    public function __construct(
        public string $label,
        public int $sign,
        public array $lines,
        public array $accounts,
        public array $except,
        public ?string $balance,
    ) {
    }

    public function names(string $number): bool
    {
        foreach ($this->except as $prefix) {
            if (str_starts_with($number, $prefix)) {
                return false;
            }
        }
        foreach ($this->accounts as $prefix) {
            if (str_starts_with($number, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
