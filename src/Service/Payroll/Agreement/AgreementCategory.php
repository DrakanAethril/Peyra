<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement;

/** A category of a collective agreement (ouvriers et employés, ETAM, cadres…) and the executive status it carries. */
final readonly class AgreementCategory
{
    public function __construct(
        public string $code,
        public string $label,
        public bool $executive,
    ) {
    }
}
