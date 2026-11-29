<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Service\Shared\Money;

/**
 * What the reconciliation of an axis with the general accounting reads (AnalyticReconciliation):
 * the general accounting's charges and products over the window, the non-incorporable ones, and
 * what the axis's sections hold - the ventilations of the lines and the analytic operations.
 */
final readonly class ReconciliationFigures
{
    public function __construct(
        /** Class 6, debit less credit. */
        public Money $charges,
        public Money $nonIncorporableCharges,
        /** Class 7, credit less debit. */
        public Money $products,
        public Money $nonIncorporableProducts,
        /** The class-6 lines' shares on the axis's sections, debit less credit. */
        public Money $ventilatedCharges,
        /** The class-7 lines' shares on the axis's sections, credit less debit. */
        public Money $ventilatedProducts,
        /** The reventilations on the axis: zero, each one moving charges between its sections. */
        public Money $reallocations,
        public Money $supplementary,
        public Money $differences,
    ) {
    }
}
