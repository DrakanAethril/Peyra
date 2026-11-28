<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/**
 * An intermediate management balance with its terms, each signed as it counts (a charge subtracted
 * reads negative), and its amount.
 */
final readonly class IntermediateAmounts
{
    /** @param list<FigurePair> $terms */
    public function __construct(
        public FigurePair $balance,
        public array $terms,
        public bool $memo,
    ) {
    }
}
