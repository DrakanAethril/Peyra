<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * One number of a post: an account starting with `prefix` goes to `post`, in the depreciation column
 * (`depreciation`) or not; `onlyWhen` takes it only when its balance is a debit (`debit`) or a credit
 * (`credit`) - the accounts the « tableau de passage » marks (D) and (C).
 */
final readonly class PlacementRule
{
    public function __construct(
        public string $prefix,
        public StatementSide $side,
        public string $post,
        public bool $depreciation,
        public ?string $onlyWhen,
    ) {
    }

    public function accepts(Money $balance): bool
    {
        return match ($this->onlyWhen) {
            'debit' => $balance->isPositive(),
            'credit' => $balance->isNegative(),
            default => true,
        };
    }

    /**
     * What an account of this balance (debit minus credit) adds to its post, in the post's natural
     * sign: gross assets and charges debit - credit, depreciation, liabilities and products credit - debit.
     */
    public function amountOf(string $number, Money $balance): Money
    {
        return match (true) {
            StatementSide::Assets === $this->side => $this->depreciation ? $balance->negated() : $balance,
            StatementSide::Liabilities === $this->side => $balance->negated(),
            default => FinancialStatements::natural($number, $balance),
        };
    }
}
