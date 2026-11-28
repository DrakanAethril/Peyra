<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * A post of a statement with its figures: for an asset the gross amount, the depreciation and the net;
 * for a liability or a line of the income statement the amount alone (`gross`, the depreciation being
 * zero). `previous` is the net of the previous exercise, null when there is none to compare.
 */
final readonly class PostAmounts
{
    /** @param list<PostAccount> $accounts */
    public function __construct(
        public StatementPost $post,
        public Money $gross,
        public Money $depreciation,
        public ?Money $previous,
        public array $accounts,
    ) {
    }

    public function net(): Money
    {
        return $this->gross->minus($this->depreciation);
    }

    /** Neither this exercise nor the previous one has an account in it: the screens leave it out. */
    public function isEmpty(): bool
    {
        return [] === $this->accounts && $this->gross->isZero() && $this->depreciation->isZero() && ($this->previous?->isZero() ?? true);
    }
}
