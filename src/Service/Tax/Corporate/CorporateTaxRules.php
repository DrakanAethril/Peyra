<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Regulatory\RegulatorySnapshot;
use Brick\Math\BigDecimal;

/**
 * The corporate tax's figures of a millésime (fiscal.corporate_tax.rates, instalments,
 * instalment_fraction, loss_carryforward), read whole; rates as exact fractions (25 % is 0.25), amounts
 * in whole euros. No rate, ceiling nor date is written in the code. Pure once built.
 */
final readonly class CorporateTaxRules
{
    /** @param list<array{month: int, day: int}> $instalmentDates */
    public function __construct(
        public BigDecimal $normalRate,
        public BigDecimal $reducedRate,
        public int $reducedProfitCeiling,
        public int $turnoverCeiling,
        public array $instalmentDates,
        public int $noInstalmentBelow,
        public BigDecimal $instalmentFraction,
        public int $balanceDay,
        public int $balanceMonthsAfterClose,
        public int $balanceMonthsAfterDecemberClose,
        public int $lossCeiling,
        public BigDecimal $lossExcessShare,
    ) {
    }

    public static function of(RegulatorySnapshot $regulatory): self
    {
        $rates = 'fiscal.corporate_tax.rates';
        $instalments = 'fiscal.corporate_tax.instalments';
        $losses = 'fiscal.corporate_tax.loss_carryforward';
        $dates = [];
        $tree = $regulatory->value($instalments)->getTree();
        $listed = \is_array($tree) ? ($tree['instalment_dates'] ?? null) : null;
        foreach (\is_array($listed) ? $listed : [] as $date) {
            if (!\is_string($date) || 1 !== preg_match('/^(\d{2})-(\d{2})$/', $date, $match) || !checkdate((int) $match[1], (int) $match[2], 2024)) {
                throw new MissingRegulatoryValue(\sprintf('%s: an instalment date is not written MM-JJ.', $instalments));
            }
            $dates[] = ['month' => (int) $match[1], 'day' => (int) $match[2]];
        }
        if ([] === $dates) {
            throw new MissingRegulatoryValue(\sprintf('%s has no instalment date.', $instalments));
        }

        return new self(
            self::percent($regulatory, $rates, 'normal_rate'),
            self::percent($regulatory, $rates, 'sme_reduced_rate'),
            $regulatory->integer($rates, 'sme_reduced_rate_profit_ceiling'),
            $regulatory->integer($rates, 'sme_turnover_ceiling'),
            $dates,
            $regulatory->integer($instalments, 'no_instalment_below'),
            $regulatory->decimal('fiscal.corporate_tax.instalment_fraction'),
            $regulatory->integer($instalments, 'balance_day'),
            $regulatory->integer($instalments, 'balance_months_after_close'),
            $regulatory->integer($instalments, 'balance_months_after_december_close'),
            $regulatory->integer($losses, 'ceiling'),
            self::percent($regulatory, $losses, 'excess_share'),
        );
    }

    private static function percent(RegulatorySnapshot $regulatory, string $key, string $path): BigDecimal
    {
        $percent = $regulatory->decimal($key, $path);

        return $percent->dividedBy(100, $percent->getScale() + 2);
    }
}
