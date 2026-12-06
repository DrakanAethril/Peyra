<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Service\Shared\Money;

/**
 * The status 212 Encaissée the platform's page proposes at levels G and B (lot 6, step 6.3e): the day of the
 * latest payment allocated to the invoice, what is left to declare, and its split by VAT rate (PaymentByRate).
 */
final readonly class CollectionProposal
{
    /** @param array<string, Money> $byRate */
    public function __construct(
        public \DateTimeImmutable $paidOn,
        public Money $amount,
        public array $byRate,
    ) {
    }
}
