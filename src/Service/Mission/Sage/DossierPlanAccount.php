<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

/** An account of the dossier as a Sage deposit reads it (DossierPlan). */
final readonly class DossierPlanAccount
{
    public function __construct(
        public string $number,
        public string $label,
        public bool $collective,
        public bool $lettrable,
    ) {
    }
}
