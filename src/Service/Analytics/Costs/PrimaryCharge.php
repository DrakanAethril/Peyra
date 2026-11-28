<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;

/**
 * One line of the primary distribution (lot 5, step 5.2): an indirect charge - an account, or an
 * analytic operation (charges supplétives, differences of incorporation) - and what each centre
 * holds of it, read from the analytic balance of the study's axis over its period.
 */
final readonly class PrimaryCharge
{
    /** @param array<string, Money> $amounts by centre code */
    public function __construct(
        public ?string $account,
        public string $label,
        public array $amounts,
    ) {
    }
}
