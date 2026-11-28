<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * An account of a post, what it brings in the post's sign this exercise and the previous one; in the
 * depreciation column or not. The result post also lists the income statement's result as a line
 * without a number.
 */
final readonly class PostAccount
{
    public function __construct(
        public string $number,
        public string $label,
        public bool $depreciation,
        public Money $amount,
        public ?Money $previous,
    ) {
    }
}
