<?php

declare(strict_types=1);

namespace App\Service\Accounting\Ledger;

use App\Entity\Accounting\Journal;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Dossier\Period;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/** An entry EntryRules accepted: its journal and period found, its lines checked. */
final readonly class EntryFields
{
    /**
     * @param list<EntryLineFields>                                                            $lines
     * @param array<int, list<array{section: AnalyticSection, rate: BigDecimal, amount: Money}>> $analytic by position in `lines`, the ventilation the Ledger writes (lot 5)
     */
    public function __construct(
        public Journal $journal,
        public Period $period,
        public array $lines,
        public array $analytic = [],
    ) {
    }
}
