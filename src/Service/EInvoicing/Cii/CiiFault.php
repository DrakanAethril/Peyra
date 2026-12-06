<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Cii;

/**
 * A rule of the simulated platform an invoice fails (CiiRules): the rule's code (« BR-CO-15 »,
 * « G1.24 », « BT-47 » for a missing datum) and the French sentence that says what is wrong.
 */
final readonly class CiiFault
{
    public function __construct(
        public string $code,
        public string $message,
    ) {
    }
}
