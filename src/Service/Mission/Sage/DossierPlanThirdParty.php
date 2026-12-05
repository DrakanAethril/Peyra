<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\ThirdParty\ThirdPartyKind;

/** A third party of the dossier as a Sage deposit reads it (DossierPlan): its code, auxiliary code, name, kind and account. */
final readonly class DossierPlanThirdParty
{
    public function __construct(
        public string $code,
        public ?string $auxiliaryCode,
        public string $name,
        public ThirdPartyKind $kind,
        /** The account it is kept on (a collective, or a general account), null when none. */
        public ?string $account,
    ) {
    }
}
