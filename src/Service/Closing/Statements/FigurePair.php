<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * A labelled figure of this exercise and of the previous one (null when there is none): a result of
 * the income statement, the net turnover, a term or a balance of the SIG.
 */
final readonly class FigurePair
{
    public function __construct(
        public string $code,
        public string $label,
        public Money $amount,
        public ?Money $previous,
    ) {
    }
}
