<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Service\Finance\Investment\LoanSchedule;
use App\Service\Shared\Money;

/**
 * What the markers of a mission's texts read beside its dossier (conception § 17.3.6, step 10.9), given by whoever
 * installs it: the sales' numbers by `ref`, the purchases of the construction no pièce carries (their totals as the
 * generator prints them), the loans with their table and dates. A mission written outside a construction has none.
 */
final readonly class MissionMarkerFacts
{
    /**
     * @param array<string, string>                                                                    $refs      the sales' numbers by `ref`
     * @param array<string, array{ht: Money, tva: Money, ttc: Money}>                                  $purchases by « supplier|number »
     * @param array<string, array{schedule: LoanSchedule, first: \DateTimeImmutable, released: \DateTimeImmutable}> $loans by code
     */
    public function __construct(
        public array $refs = [],
        public array $purchases = [],
        public array $loans = [],
    ) {
    }
}
