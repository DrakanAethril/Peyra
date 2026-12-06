<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Service\Shared\Portal\PortalFault;

/**
 * What the simulated platform makes of an invoice it is given (lot 6, step 6.3d): a refusal - the
 * invoice is not for the platform at all (a private customer, a customer abroad, a dossier that does
 * not issue yet): nothing is deposited, at any level -, or the motives of a rejection, empty when
 * the platform accepts.
 */
final readonly class PlatformCheck
{
    /** @param list<PortalFault> $faults */
    public function __construct(
        public ?string $refusal,
        public array $faults,
    ) {
    }

    public function accepts(): bool
    {
        return null === $this->refusal && [] === $this->faults;
    }

    /** A duplicate is never kept, even rejected: its seller, number and year are another invoice's. */
    public function isDuplicate(): bool
    {
        foreach ($this->faults as $fault) {
            if (PlatformControls::DUPLICATE === $fault->code) {
                return true;
            }
        }

        return false;
    }
}
