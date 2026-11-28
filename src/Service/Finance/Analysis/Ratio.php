<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A ratio of the financial analysis (step 5.4b): its family (structure, activité, rentabilité,
 * rotation), its value to two decimals - null when its denominator is zero or a figure it needs is
 * missing (the previous exercise) -, its unit and how it is made.
 */
final readonly class Ratio
{
    public function __construct(
        public string $key,
        public string $family,
        public string $label,
        public ?BigDecimal $value,
        public string $unit,
        public string $formula,
    ) {
    }

    public function cell(): string
    {
        return 'ratio.'.$this->key;
    }

    /** The value in hundredths, as the cells of « Aucun filet » keep it. */
    public function hundredths(): ?Money
    {
        return null === $this->value ? null : Money::cents($this->value->getUnscaledValue()->toInt());
    }
}
