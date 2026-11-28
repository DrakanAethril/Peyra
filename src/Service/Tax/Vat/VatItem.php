<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * What one entry brings to the VAT return for one operation: the base and the tax in cents, the rate
 * (a key of `fiscal.vat.rates`; null for an exempt operation or a deduction whose rate does not read),
 * and where it comes from - the entry and the accounts of its base and of its tax.
 */
final readonly class VatItem
{
    /**
     * @param list<string> $baseAccounts
     * @param list<string> $taxAccounts
     */
    public function __construct(
        public VatOperation $operation,
        public ?string $rate,
        public int $base,
        public int $tax,
        public int $entryId,
        public string $document,
        public \DateTimeImmutable $date,
        public string $label,
        public array $baseAccounts,
        public array $taxAccounts,
    ) {
    }
}
