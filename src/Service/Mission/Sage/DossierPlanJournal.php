<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Enum\Accounting\JournalType;

/** A journal of the dossier as a Sage deposit reads it (DossierPlan): its code, label, type, a bank or cash journal's counterpart. */
final readonly class DossierPlanJournal
{
    public function __construct(
        public string $code,
        public string $label,
        public JournalType $type,
        public ?string $counterpart,
    ) {
    }
}
