<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\Money;

/**
 * One figure of the dossier's dashboard over a window: an amount, or a number of days; null when it
 * cannot be computed (a delay over a window without sales), with the reason in `missing`.
 */
final readonly class Indicator
{
    public function __construct(
        public IndicatorKey $key,
        public Money|int|null $value,
        public ?string $missing = null,
    ) {
    }

    public function isDays(): bool
    {
        return $this->key->isDays();
    }
}
