<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Mission\SageSetAsideReason;

/** An entry of a Sage export its deposit does not write (SageDepositPlan): its reason and the sentence that says it. */
final readonly class SageSetAside
{
    public function __construct(
        public SageFecEntry $entry,
        public SageSetAsideReason $reason,
        public string $message,
    ) {
    }
}
