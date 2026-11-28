<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Closing\Statements\StatementsReading;
use App\Service\Shared\Money;

/**
 * A financial analysis as the screens read it (step 5.4a): the statements it stands on (with why
 * there are none), the retreatments saved and those applied, what the books propose for the external
 * staff and the lease payments, the two analyses - null when the statements are not available.
 */
final readonly class FinancialAnalysisReading
{
    /** @param array<string, int|null> $saved */
    public function __construct(
        public StatementsReading $statements,
        public array $saved,
        public Money $proposedStaff,
        public Money $proposedLease,
        public Retreatments $retreatments,
        public ?ManagementResult $management,
        public ?FunctionalResult $functional,
    ) {
    }

    /** @return array<string, Money> every cell of both analyses */
    public function cells(): array
    {
        return [...$this->management?->cells() ?? [], ...$this->functional?->cells() ?? []];
    }
}
