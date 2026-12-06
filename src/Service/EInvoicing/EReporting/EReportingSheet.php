<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\EInvoicing\EReportingPreparation;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Service\Shared\Portal\PortalFault;

/**
 * One period of the e-reporting as its screen reads it (lot 6, steps 6.3h and 6.3i): its kind, where it stands, what it transmits
 * with the draft's choices, the draft, its transmissions (the accepted one apart) and what the platform would say
 * of it on the dossier's date.
 */
final readonly class EReportingSheet
{
    /**
     * @param list<EReportingFiling> $filings
     * @param list<PortalFault>      $faults
     */
    public function __construct(
        public EReportingKind $kind,
        public EReportingPeriod $period,
        public EReportingPeriodState $state,
        public EReportingContent $content,
        public ?EReportingPreparation $preparation,
        public array $filings,
        public ?EReportingFiling $deposited,
        public array $faults,
    ) {
    }
}
