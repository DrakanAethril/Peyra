<?php

declare(strict_types=1);

namespace App\Service\Dossier;

/**
 * The French intra-Community VAT number of a SIREN: « FR », a two-digit key, the SIREN - the key being
 * (12 + 3 × (SIREN mod 97)) mod 97. A construction « Avec Claude » computes it (the format refuses it as computed by
 * Peyra, step 10.2).
 */
final class IntraCommunityVatNumber
{
    public static function fromSiren(string $siren): string
    {
        if (1 !== preg_match('/^\d{9}$/', $siren)) {
            throw new \InvalidArgumentException('A SIREN has nine digits.');
        }

        return \sprintf('FR%02d%s', (12 + 3 * ((int) $siren % 97)) % 97, $siren);
    }
}
