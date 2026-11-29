<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/** A coherence control evaluated: both sides in whole euros. */
final readonly class LiasseCheck
{
    public function __construct(
        public LiasseControlRule $rule,
        public int $left,
        public int $right,
    ) {
    }

    public function holds(): bool
    {
        return $this->left === $this->right;
    }

    /** Left minus right. */
    public function gap(): int
    {
        return $this->left - $this->right;
    }
}
