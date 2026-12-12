<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

use App\Service\Shared\Money;

/**
 * The stock the plausibility report corrects its gross margin and its provisional result with (step 10.Q, the user's
 * decision of 2026-12-12): cost of goods sold = purchases + opening stock - closing stock. Read from the template once
 * months are assembled (DossierBuildHistory): the stock accounts of the à-nouveaux, the stock at the start of the months
 * the operations cover and at the ledger's last day, valued by the Stocks module (StockReader) - every stock of a
 * construction is a tracked article's. A closing stock is only known through an inventory of its month (a `stock_count`
 * of the construction, valued by the Stocks module) or a variation the ledger books (the stock accounts then say it):
 * a till's takings and the consumption of raw materials write no exit, so the Stocks module alone is not the stock -
 * otherwise `closing` is null and the report says so rather than measure a false rate.
 */
final readonly class PlausibilityStock
{
    /**
     * @param Money  $exerciseOpening the stock accounts (class 3 but 39) of the à-nouveaux, on the exercise's first day
     * @param Money  $windowOpening   the stock before the first month the operations cover
     * @param ?Money $closing         the stock at the ledger's last day, null when neither an inventory of that month nor the ledger makes it known
     * @param string $closingMonth    the ledger's last month (« 2026-03 »)
     * @param bool   $booked          the ledger already books a variation of stock (603) in the exercise to that day
     * @param bool   $held            the dossier holds a stock: at the opening, before the months covered or at the last day
     */
    public function __construct(
        public Money $exerciseOpening,
        public Money $windowOpening,
        public ?Money $closing,
        public string $closingMonth,
        public bool $booked,
        public bool $held,
    ) {
    }
}
