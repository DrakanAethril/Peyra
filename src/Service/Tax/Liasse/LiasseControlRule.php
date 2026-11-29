<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * A coherence control between the tables (fiscal.corporate_tax.liasse_controls): two sums of cases that
 * must be equal (« -XX » subtracts one). `portal`: the simulated portal refuses a return that fails it.
 * `tolerance`: the whole euros two tables fed apart may differ by from rounding each case to the euro
 * (the annexed tables, step 3.7c); zero for the others.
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
        public int $tolerance = 0,
    ) {
    }
}
