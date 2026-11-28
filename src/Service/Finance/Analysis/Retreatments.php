<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * The retreatments of a financial analysis (step 5.4a), what the books do not say: the external staff
 * (account 621, moved from the external charges to the staff costs), the lease (« crédit-bail »: the
 * payments of the exercise, account 612, split into a depreciation and an interest; the original value
 * and the depreciation accumulated since the lease began, for the functional balance sheet) and the
 * bills discounted and not yet due (« effets escomptés non échus »: a receivable and a bank debt again).
 */
final readonly class Retreatments
{
    public function __construct(
        public Money $externalStaff,
        public Money $leasePayments,
        public Money $leaseDepreciation,
        public Money $leaseOrigin,
        public Money $leaseAccumulated,
        public Money $discountedBills,
    ) {
    }

    public static function none(): self
    {
        return new self(Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero());
    }

    /** The part of the lease payments that pays interest: the payments less the depreciation. */
    public function leaseInterest(): Money
    {
        return $this->leasePayments->minus($this->leaseDepreciation);
    }

    /** What remains due on the lease, a financial debt: the original value less the depreciation accumulated. */
    public function leaseDebt(): Money
    {
        return $this->leaseOrigin->minus($this->leaseAccumulated);
    }
}
