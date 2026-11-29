<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * A coherence control between the tables (fiscal.corporate_tax.liasse_controls): two sums of cases that
 * must be equal (« -XX » subtracts one). `portal`: the simulated portal refuses a return that fails it.
 */
final readonly class LiasseControlRule
{
    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    public function __construct(
        public string $key,
        public string $label,
        public array $left,
        public array $right,
        public bool $portal,
    ) {
    }
}
