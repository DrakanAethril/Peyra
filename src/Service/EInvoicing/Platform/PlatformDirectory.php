<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

/**
 * The directory of the simulated platform (lot 6, step 6.3d, pure), read in the dossier's third
 * parties - there is no directory to edit: a recipient is « raccordé » when a third party carries its
 * SIREN and is a professional (not a private person) established in France, with a SIREN of valid
 * form (nine digits, G1.63; its key is never checked, the fictitious ones are invalid by
 * construction). Anything else is unknown to the platform (motive DEST_INC).
 */
final class PlatformDirectory
{
    /**
     * @param list<array{siren: ?string, individual: bool, country: ?string}> $parties the dossier's third parties
     */
    public static function isConnected(array $parties, ?string $siren): bool
    {
        if (!self::isWellFormed($siren)) {
            return false;
        }
        foreach ($parties as $party) {
            if ($party['siren'] === $siren && self::connects($party['individual'], $party['country'], $party['siren'])) {
                return true;
            }
        }

        return false;
    }

    /** One party: a professional, established in France (no country reads as France), with a SIREN of valid form. */
    public static function connects(bool $individual, ?string $country, ?string $siren): bool
    {
        return !$individual && \in_array($country, [null, '', 'FR'], true) && self::isWellFormed($siren);
    }

    public static function isWellFormed(?string $siren): bool
    {
        return null !== $siren && 1 === preg_match('/^\d{9}$/', $siren);
    }
}
