<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\EInvoicing\EReportingFiling;
use App\Service\Shared\Portal\PortalFault;

/**
 * What « Déposer » came to (lot 6, step 6.3h), like an invoice's deposit: the transmission kept - 300 Déposée,
 * or 301 Rejetée with its motives at levels A and 0 -, or nothing kept: a refusal (nothing to transmit) or the
 * motives the platform found before sending (G and B).
 */
final readonly class EReportingOutcome
{
    /** @param list<PortalFault> $faults */
    private function __construct(
        public ?EReportingFiling $filing,
        public ?string $refusal,
        public array $faults,
    ) {
    }

    public static function kept(EReportingFiling $filing): self
    {
        return new self($filing, null, $filing->getFaults());
    }

    public static function refused(string $refusal): self
    {
        return new self(null, $refusal, []);
    }

    /** @param list<PortalFault> $faults */
    public static function stopped(array $faults): self
    {
        return new self(null, null, $faults);
    }
}
