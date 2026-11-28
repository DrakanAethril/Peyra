<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use Brick\Math\BigDecimal;

/**
 * The dossier's analytic codes as a ventilation reads them (lot 5, step 5.1): its sections and their
 * axes, its keys, and per account its ventilation by default and whether it is non incorporable.
 * `lineShares()` is the one reading of a line's Analytique cell - a pure function, for the grid's
 * check and the Ledger alike.
 */
final readonly class AnalyticCatalogue
{
    /**
     * @param array<string, string> $sectionAxes     by section code, its axis's code
     * @param array<string, string> $keySpecs        by key code, its ventilation
     * @param array<string, string> $defaults        by « #<account number> » (a number as a key would become an integer), the ventilation by default
     * @param array<string, true>   $nonIncorporable by « #<account number> »
     */
    public function __construct(
        public array $sectionAxes = [],
        public array $keySpecs = [],
        public array $defaults = [],
        public array $nonIncorporable = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->sectionAxes;
    }

    public function isNonIncorporable(string $account): bool
    {
        return isset($this->nonIncorporable['#'.$account]);
    }

    public function defaultOf(string $account): string
    {
        return $this->defaults['#'.$account] ?? '';
    }

    /**
     * The shares of a line on `$account` (its number, its class digit) whose Analytique cell holds
     * `$text`: the text read, or, left empty, the account's ventilation by default. Only charges and
     * products are ventilated, never a non-incorporable account.
     */
    public function lineShares(string $account, int $class, string $text): AnalyticSpecResult
    {
        $ventilable = (6 === $class || 7 === $class) && !$this->isNonIncorporable($account);
        if ('' === trim($text)) {
            return $ventilable && '' !== $this->defaultOf($account)
                ? AnalyticSpec::resolve($this->defaultOf($account), $this->sectionAxes, $this->keySpecs)
                : new AnalyticSpecResult([]);
        }
        if (6 !== $class && 7 !== $class) {
            return AnalyticSpecResult::refused('Seuls les comptes de charges (classe 6) et de produits (classe 7) se ventilent.');
        }
        if (!$ventilable) {
            return AnalyticSpecResult::refused(\sprintf('Le compte %s est non incorporable : il ne se ventile pas.', $account));
        }

        return AnalyticSpec::resolve($text, $this->sectionAxes, $this->keySpecs);
    }

    /**
     * The axes a line leaves partly unventilated, with the rate they hold.
     *
     * @param list<AnalyticShare> $shares
     *
     * @return array<string, BigDecimal> by axis code
     */
    public static function partialAxes(array $shares): array
    {
        return array_filter(AnalyticSpec::axisTotals($shares), static fn (BigDecimal $total): bool => $total->isLessThan(100));
    }
}
