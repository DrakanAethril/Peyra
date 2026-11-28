<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/**
 * A post of the balance sheet or a line of the income statement, as the layout names it: its code
 * (internal to Peyra, not the tax return's), its rubric, its label and the heading it sits under
 * (« Immobilisations corporelles »). `result`: the post that receives the income statement's result
 * while the exercise is not closed. `verified` false: completed or transposed, listed in A-VERIFIER.md.
 */
final readonly class StatementPost
{
    public function __construct(
        public string $code,
        public StatementSide $side,
        public string $rubric,
        public string $label,
        public ?string $heading,
        public bool $result,
        public bool $verified,
    ) {
    }
}
