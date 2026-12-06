<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/**
 * A postal address of the CII XML (BG-5, BG-8, BG-15): up to three street lines, a postal code, a
 * city and a country (ISO 3166, « FR »), the only part the norm requires (BT-40, BT-55, BT-80). An
 * empty country is a missing one: CiiRules names it.
 */
final readonly class CiiAddress
{
    /** @param list<string> $lines up to three */
    public function __construct(
        public array $lines,
        public ?string $postalCode,
        public ?string $city,
        public string $country,
    ) {
        if (\count($lines) > 3) {
            throw new \LogicException('An address of the CII XML has three street lines at most.');
        }
    }
}
