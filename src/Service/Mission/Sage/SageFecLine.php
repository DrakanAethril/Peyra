<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Service\Shared\Money;

/**
 * One line of a Sage export as read (step 8.1): its codes as Sage wrote them - matched to the
 * dossier's later (step 8.2) -, and its amount netted on one side.
 */
final readonly class SageFecLine
{
    public function __construct(
        /** The line's number in the file. */
        public int $line,
        /** CompteNum, as written: three to thirteen digits in Sage, judged by the correspondences. */
        public string $account,
        public string $accountLabel,
        /** CompAuxNum, '' when the line has no third party. */
        public string $auxiliary,
        public string $auxiliaryLabel,
        public string $label,
        public Money $debit,
        public Money $credit,
    ) {
    }
}
