<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** A share of the value added: who receives it, how much, its percentage of the value added (null when it is zero). */
final readonly class ValueAddedShare
{
    public function __construct(
        public string $key,
        public string $label,
        public Money $amount,
        public ?BigDecimal $percent,
        public string $formula,
    ) {
    }
}
