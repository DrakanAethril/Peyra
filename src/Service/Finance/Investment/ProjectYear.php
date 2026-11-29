<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Money;
use Brick\Math\BigRational;

/**
 * One year of a project's cash flows (year 0: the outlay). The CAF is the net result plus the
 * depreciation; the flow is the CAF plus the signed amounts of the year: the outlay and the working
 * capital (negative, year 0), the resale value net of tax and the working capital recovered
 * (positive, the last year).
 */
final readonly class ProjectYear
{
    public function __construct(
        public int $year,
        public Money $revenue,
        public Money $charges,
        public Money $depreciation,
        public Money $tax,
        public Money $investment,
        public Money $workingCapital,
        public Money $residual,
        public Money $flow,
        public BigRational $coefficient,
        public Money $discounted,
        public Money $cumulative,
    ) {
    }

    /** Excédent brut d'exploitation: revenue − cash charges. */
    public function ebe(): Money
    {
        return $this->revenue->minus($this->charges);
    }

    public function beforeTax(): Money
    {
        return $this->ebe()->minus($this->depreciation);
    }

    public function net(): Money
    {
        return $this->beforeTax()->minus($this->tax);
    }

    public function caf(): Money
    {
        return $this->net()->plus($this->depreciation);
    }
}
