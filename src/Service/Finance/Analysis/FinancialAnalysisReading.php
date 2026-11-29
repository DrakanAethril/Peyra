<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Closing\Statements\StatementsReading;
use App\Service\Shared\Money;

/**
 * A financial analysis as the screens read it (steps 5.4a and 5.4b): the statements it stands on (with
 * why there are none), the retreatments saved and those applied, what the books propose for the
 * external staff and the lease payments, the two analyses - null when the statements are not
 * available -, then the ratios of the exercise and of the previous one (null without it), the funding
 * and cash flow tables (null without a previous balance sheet: `before` names it), the comparison of
 * the two exercises (null without the previous one) and the student's comment.
 */
final readonly class FinancialAnalysisReading
{
    /**
     * @param array<string, int|null>                 $saved
     * @param list<Ratio>                             $ratios
     * @param list<Ratio>|null                        $previousRatios
     * @param array<string, list<ComparisonLine>>|null $comparison
     * @param array<string, string>                   $comments
     */
    public function __construct(
        public StatementsReading $statements,
        public array $saved,
        public Money $proposedStaff,
        public Money $proposedLease,
        public Retreatments $retreatments,
        public ?ManagementResult $management,
        public ?FunctionalResult $functional,
        public array $ratios = [],
        public ?array $previousRatios = null,
        public ?FundingResult $funding = null,
        public ?string $before = null,
        public ?array $comparison = null,
        public array $comments = [],
    ) {
    }

    /** @return array<string, Money> every cell of the analyses */
    public function cells(): array
    {
        $cells = [...$this->management?->cells() ?? [], ...$this->functional?->cells() ?? []];
        foreach ($this->ratios as $ratio) {
            $value = $ratio->hundredths();
            if (null !== $value) {
                $cells[$ratio->cell()] = $value;
            }
        }

        return [...$cells, ...$this->funding?->cells() ?? []];
    }
}
