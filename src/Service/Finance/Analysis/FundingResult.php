<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * What FundingTable works out (step 5.4b): the uses and resources of the funding table (part I), the
 * allocation of the change of the working capital (part II), the three cash flows, and the working
 * capital and the net cash of both balance sheets - which is how the two identities are checked.
 * `balanced`: both balance sheets balance (no account outside a post).
 */
final readonly class FundingResult
{
    /**
     * @param list<AnalysisLine> $uses
     * @param list<AnalysisLine> $resources
     * @param list<AnalysisLine> $allocation
     * @param list<AnalysisLine> $activity
     * @param list<AnalysisLine> $investment
     * @param list<AnalysisLine> $financing
     */
    public function __construct(
        public array $uses,
        public Money $usesTotal,
        public array $resources,
        public Money $resourcesTotal,
        public Money $workingCapitalBefore,
        public Money $workingCapitalNow,
        public array $allocation,
        public array $activity,
        public array $investment,
        public array $financing,
        public Money $netCashBefore,
        public Money $netCashNow,
        public bool $balanced,
    ) {
    }

    /** Variation du fonds de roulement net global: resources − uses. */
    public function workingCapitalChange(): Money
    {
        return $this->resourcesTotal->minus($this->usesTotal);
    }

    /** The first identity: the table's change of the FRNG is the change between the two balance sheets. */
    public function agrees(): bool
    {
        return $this->workingCapitalChange()->equals($this->workingCapitalNow->minus($this->workingCapitalBefore));
    }

    public function activityFlow(): Money
    {
        return self::total($this->activity);
    }

    public function investmentFlow(): Money
    {
        return self::total($this->investment);
    }

    public function financingFlow(): Money
    {
        return self::total($this->financing);
    }

    public function cashChange(): Money
    {
        return $this->activityFlow()->plus($this->investmentFlow())->plus($this->financingFlow());
    }

    /** The second identity: the three flows add up to the change of the net cash. */
    public function flowsAgree(): bool
    {
        return $this->cashChange()->equals($this->netCashNow->minus($this->netCashBefore));
    }

    /** @return array<string, Money> the figures a student fills at « Aucun filet » */
    public function cells(): array
    {
        $cells = ['funding.CAF' => $this->resources[0]->amount, 'funding.E' => $this->usesTotal, 'funding.R' => $this->resourcesTotal, 'funding.dFRNG' => $this->workingCapitalChange()];
        foreach ($this->allocation as $line) {
            if (null !== $line->cell) {
                $cells[$line->cell] = $line->amount;
            }
        }

        return [...$cells, 'flows.activity' => $this->activityFlow(), 'flows.investment' => $this->investmentFlow(), 'flows.financing' => $this->financingFlow(), 'flows.dTN' => $this->cashChange()];
    }

    /** @param list<AnalysisLine> $lines */
    private static function total(array $lines): Money
    {
        return Money::sum(array_map(static fn (AnalysisLine $line): Money => $line->amount, $lines));
    }
}
