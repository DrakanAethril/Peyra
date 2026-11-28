<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/** A line of the retreated management balances: as the PCG reads it, the retreatment, the result. */
final readonly class RetreatedLine
{
    public function __construct(
        public string $label,
        public Money $pcg,
        public Money $change,
        public Money $retreated,
        public string $formula,
        public ?string $cell,
    ) {
    }
}
