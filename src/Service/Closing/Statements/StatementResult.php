<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

/**
 * A result of the income statement (« 1. Résultat d'exploitation (I - II) »), drawn after the rubric
 * `after`: the sum of rubrics, each `-II` subtracted. `net`: the result of the exercise.
 */
final readonly class StatementResult
{
    /** @param list<string> $sum */
    public function __construct(
        public string $code,
        public string $after,
        public string $label,
        public array $sum,
        public bool $net,
    ) {
    }
}
