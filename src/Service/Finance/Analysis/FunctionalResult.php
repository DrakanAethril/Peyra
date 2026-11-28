<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * The functional balance sheet worked out (step 5.4a): its masses, then the working capital (FRNG),
 * the working capital requirement (operating, outside operations, whole) and the net cash. `gap`: the
 * financial statements' own gap (an account with no post); when it is zero, uses equal resources and
 * FRNG − BFR = TN.
 */
final readonly class FunctionalResult
{
    /** @param array<string, FunctionalMassAmounts> $masses by FunctionalMass value */
    public function __construct(
        public array $masses,
        public Money $gap,
    ) {
    }

    public function mass(FunctionalMass $mass): FunctionalMassAmounts
    {
        return $this->masses[$mass->value] ?? new FunctionalMassAmounts($mass, [], Money::zero());
    }

    public function total(FunctionalMass $mass): Money
    {
        return $this->mass($mass)->total;
    }

    public function stableResources(): Money
    {
        return $this->total(FunctionalMass::OwnResources)->plus($this->total(FunctionalMass::FinancialDebts));
    }

    public function uses(): Money
    {
        return Money::sum(array_map(fn (FunctionalMass $mass): Money => $this->total($mass), array_filter(FunctionalMass::cases(), static fn (FunctionalMass $mass): bool => $mass->isUse())));
    }

    public function resources(): Money
    {
        return Money::sum(array_map(fn (FunctionalMass $mass): Money => $this->total($mass), array_filter(FunctionalMass::cases(), static fn (FunctionalMass $mass): bool => !$mass->isUse())));
    }

    /** Fonds de roulement net global: stable resources − stable uses. */
    public function workingCapital(): Money
    {
        return $this->stableResources()->minus($this->total(FunctionalMass::StableUses));
    }

    public function operatingRequirement(): Money
    {
        return $this->total(FunctionalMass::OperatingAssets)->minus($this->total(FunctionalMass::OperatingLiabilities));
    }

    public function otherRequirement(): Money
    {
        return $this->total(FunctionalMass::OtherAssets)->minus($this->total(FunctionalMass::OtherLiabilities));
    }

    public function requirement(): Money
    {
        return $this->operatingRequirement()->plus($this->otherRequirement());
    }

    /** Trésorerie nette: active − passive cash. */
    public function netCash(): Money
    {
        return $this->total(FunctionalMass::CashAssets)->minus($this->total(FunctionalMass::CashLiabilities));
    }

    public function isBalanced(): bool
    {
        return $this->uses()->equals($this->resources());
    }

    /** @return array<string, Money> the figures a student fills at « Aucun filet », by cell */
    public function cells(): array
    {
        $cells = [];
        foreach (FunctionalMass::cases() as $mass) {
            $cells['functional.'.$mass->value] = $this->total($mass);
        }
        $cells['functional.RS'] = $this->stableResources();
        $cells['functional.FRNG'] = $this->workingCapital();
        $cells['functional.BFRE'] = $this->operatingRequirement();
        $cells['functional.BFRHE'] = $this->otherRequirement();
        $cells['functional.BFR'] = $this->requirement();
        $cells['functional.TN'] = $this->netCash();

        return $cells;
    }
}
