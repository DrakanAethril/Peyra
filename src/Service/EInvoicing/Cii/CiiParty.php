<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/**
 * The seller (BG-4) or the buyer (BG-7) of the CII XML: its name, its SIREN (BT-30, BT-47, scheme
 * 0002), its electronic address (BT-34, BT-49: the SIREN under scheme 0225 in Peyra), its postal
 * address and its VAT number (BT-31, BT-48).
 */
final readonly class CiiParty
{
    public function __construct(
        public string $name,
        public ?string $siren,
        public ?string $electronicAddress,
        public ?CiiAddress $address,
        public ?string $vatNumber,
    ) {
    }
}
