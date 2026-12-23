<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/** A line of an entry as the VAT reading needs it: its account, its amounts in cents, its third party's country. */
final readonly class VatLineFact
{
    public function __construct(
        public string $account,
        public int $debit,
        public int $credit,
        public ?string $country = null,
        /** The third party is a private person (not a taxable person). */
        public bool $individual = false,
    ) {
    }
}
