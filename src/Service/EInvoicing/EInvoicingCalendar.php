<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

/**
 * The legal days a company of one size enters the reform (lot 6, step 6.3a): the issuing of electronic
 * invoices and the e-reporting (dated values `fiscal.einvoicing.issuing_from` and
 * `fiscal.einvoicing.ereporting_from`, read at the dossier's date).
 */
final readonly class EInvoicingCalendar
{
    public function __construct(
        public \DateTimeImmutable $issuingFrom,
        public \DateTimeImmutable $eReportingFrom,
    ) {
    }
}
