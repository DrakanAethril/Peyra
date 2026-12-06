<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Enum\EInvoicing\CompanySize;

/** The e-invoicing settings EInvoicingSettingsRules accepted, ready to write (a null day: the legal one). */
final readonly class EInvoicingSettingsFields
{
    public function __construct(
        public CompanySize $companySize,
        public ?\DateTimeImmutable $issuingFrom,
        public ?\DateTimeImmutable $eReportingFrom,
        public string $platformName,
        public string $platformNumber,
    ) {
    }
}
