<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

/** A programmed customer's answer the platform has to write on an invoice, and the dossier's day it fell due (step 6.3e). */
final readonly class DueResponse
{
    public function __construct(
        public int $invoice,
        public CustomerResponse $response,
        public \DateTimeImmutable $dueOn,
    ) {
    }
}
