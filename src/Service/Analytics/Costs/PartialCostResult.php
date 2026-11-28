<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * A partial-cost study calculated (lot 5, step 5.2b): each product's marges, the totals of the
 * compte de résultat différentiel, the fixed charges line by line (of which specific and common),
 * the threshold and what it gives - point mort, marge and indice de sécurité, levier opérationnel -
 * and the rational imputation of the centres' fixed charges.
 *
 * A threshold exists when the marge sur coût variable is positive; the point mort is a day of the
 * period only when the threshold is reached within it; the levier opérationnel only for a positive
 * result.
 */
final readonly class PartialCostResult
{
    /**
     * @param list<PartialProductCosts> $products
     * @param list<CostLine>            $fixed
     * @param list<RationalRow>         $rational
     */
    public function __construct(
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public int $periodDays,
        public array $products,
        public Money $sales,
        public Money $variable,
        public Money $margin,
        public ?BigDecimal $rate,
        public array $fixed,
        public Money $fixedTotal,
        public Money $specific,
        public Money $common,
        public Money $result,
        public ?Money $threshold,
        public ?BigDecimal $thresholdDays,
        public ?\DateTimeImmutable $pointMort,
        public ?Money $safety,
        public ?BigDecimal $safetyIndex,
        public ?BigDecimal $leverage,
        public array $rational,
    ) {
    }

    /**
     * Every figure a student finds, by cell id, as FullCostResult::cells(): amounts in cents, and a
     * ratio - a rate in percent, a coefficient, a quantity, days - in hundredths, typed and compared
     * the way an amount is (« 65,48 »).
     *
     * @return array<string, Money>
     */
    public function cells(): array
    {
        $cells = [];
        foreach ($this->products as $costs) {
            foreach ($costs->lines as $line) {
                if ('' !== $line->id) {
                    $cells[$line->id] = $line->amount;
                    if ($line->total && null !== $line->unit) {
                        $cells[$line->id.'.unit'] = $line->unit;
                    }
                }
            }
            $code = $costs->product->code;
            self::ratio($cells, 'partial.'.$code.'.rate', $costs->rate);
            self::ratio($cells, 'partial.'.$code.'.threshold_quantity', $costs->thresholdQuantity);
        }
        foreach ($this->fixed as $line) {
            if ('' !== $line->id) {
                $cells[$line->id] = $line->amount;
            }
        }
        $cells['partial.margin'] = $this->margin;
        $cells['partial.fixed'] = $this->fixedTotal;
        $cells['partial.common'] = $this->common;
        $cells['partial.result'] = $this->result;
        self::ratio($cells, 'partial.rate', $this->rate);
        if (null !== $this->threshold) {
            $cells['partial.threshold'] = $this->threshold;
        }
        self::ratio($cells, 'partial.threshold_days', $this->thresholdDays);
        if (null !== $this->safety) {
            $cells['partial.safety'] = $this->safety;
        }
        self::ratio($cells, 'partial.safety_index', $this->safetyIndex);
        self::ratio($cells, 'partial.leverage', $this->leverage);
        foreach ($this->rational as $row) {
            $code = $row->split->centre->code;
            $cells['rational.'.$code.'.variable'] = $row->split->variable;
            $cells['rational.'.$code.'.fixed'] = $row->split->fixed;
            $cells['rational.'.$code.'.imputed_fixed'] = $row->imputedFixed;
            $cells['rational.'.$code.'.difference'] = $row->difference;
            if (null !== $row->unitCost) {
                $cells['rational.'.$code.'.uo'] = $row->unitCost;
            }
        }

        return $cells;
    }

    /** @param array<string, Money> $cells */
    private static function ratio(array &$cells, string $id, ?BigDecimal $value): void
    {
        if (null !== $value) {
            $cells[$id] = Money::cents($value->toScale(2)->getUnscaledValue()->toInt());
        }
    }
}
