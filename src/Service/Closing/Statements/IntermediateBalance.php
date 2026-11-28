<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/**
 * An intermediate management balance (« Valeur ajoutée »): the sum of its terms. `memo`: shown apart,
 * not a link of the chain (the gains and losses on disposals).
 */
final readonly class IntermediateBalance
{
    /** @param list<IntermediateTerm> $terms */
    public function __construct(
        public string $code,
        public string $label,
        public array $terms,
        public bool $memo,
    ) {
    }
}
