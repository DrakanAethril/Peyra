<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/**
 * A preceding invoice (BG-3): its number (BT-25) and its date (BT-26) - the invoice a credit note
 * corrects, the deposit invoices a final invoice deducts.
 */
final readonly class CiiReference
{
    public function __construct(
        public string $number,
        public ?\DateTimeImmutable $date,
    ) {
    }
}
