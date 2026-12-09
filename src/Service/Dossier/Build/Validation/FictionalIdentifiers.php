<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Payroll\Sex;
use App\Service\Payroll\Employee\Nir;

/**
 * What makes an identifier of a built dossier fictitious by construction (conception § 17.4.2, family 4): each check
 * answers null when the value is fictitious, else the sentence that says why it is not. Pure, on primitives. Names of
 * people and companies cannot be checked: they go to the plausibility report and to the teacher's attestation.
 */
final class FictionalIdentifiers
{
    /** A SIREN: nine digits, starting with 999, and failing the Luhn check (a real SIREN passes it). */
    public static function sirenFault(string $siren): ?string
    {
        if (1 !== preg_match('/^999\d{6}$/', $siren)) {
            return \sprintf('Le SIREN « %s » n’est pas fictif : neuf chiffres commençant par 999 sont attendus.', $siren);
        }
        if (self::luhn($siren)) {
            return \sprintf('Le SIREN « %s » passe le contrôle de Luhn : il pourrait être celui d’une vraie entreprise.', $siren);
        }

        return null;
    }

    /** A SIRET (the SIREN and the five digits of the NIC), failing the Luhn check. */
    public static function siretFault(string $siren, string $nic): ?string
    {
        if (1 !== preg_match('/^\d{5}$/', $nic)) {
            return \sprintf('Le NIC « %s » compte cinq chiffres.', $nic);
        }
        if (self::luhn($siren.$nic)) {
            return \sprintf('Le SIRET « %s%s » passe le contrôle de Luhn : change le NIC.', $siren, $nic);
        }

        return null;
    }

    /** An IBAN: « FR00 », a key that is never valid, then 23 letters or digits. */
    public static function ibanFault(string $iban): ?string
    {
        return 1 === preg_match('/^FR00[0-9A-Z]{23}$/', $iban) ? null : \sprintf('L’IBAN « %s » n’est pas fictif : « FR00 » suivi de 23 chiffres ou lettres majuscules, sans espace, est attendu.', $iban);
    }

    /** A NIR: fifteen characters agreeing with the sex and the birth (Nir::fault()), and the key « 00 ». */
    public static function nirFault(string $nir, Sex $sex, \DateTimeImmutable $birthDate): ?string
    {
        $fault = Nir::fault($nir, $sex, $birthDate);
        if (null !== $fault) {
            return $fault;
        }

        return str_ends_with($nir, '00') ? null : \sprintf('Le NIR « %s » doit finir par la clé 00, qui n’est jamais valide.', $nir);
    }

    /**
     * The VAT number of a foreign third party: the country's prefix, then nines only (letters a country writes around
     * them allowed: `IT99999999999`, `CHE999999999TVA`). A French third party carries none: Peyra computes it.
     */
    public static function vatFault(string $vat, ?string $country): ?string
    {
        if (null === $country || 'FR' === strtoupper($country)) {
            return 'Un tiers français ne porte pas de numéro de TVA : Peyra le calcule sur son SIREN.';
        }
        if (1 !== preg_match('/^[A-Z]{2}[A-Z0-9]+$/', $vat) || str_starts_with($vat, 'FR')) {
            return \sprintf('Le numéro de TVA « %s » ne commence pas par le préfixe d’un pays étranger.', $vat);
        }
        $digits = (string) preg_replace('/\D/', '', substr($vat, 2));
        if (\strlen($digits) < 8 || '' !== trim($digits, '9')) {
            return \sprintf('Le numéro de TVA « %s » n’est pas fictif : après le préfixe du pays, des 9 seulement (au moins huit).', $vat);
        }

        return null;
    }

    /** An email address whose domain ends with `.example`, the name reserved for examples (RFC 2606). */
    public static function emailFault(string $email): ?string
    {
        return 1 === preg_match('/^[^@\s]+@[^@\s]+\.example$/', $email) ? null : \sprintf('Le courriel « %s » n’est pas fictif : son domaine doit finir par .example.', $email);
    }

    /**
     * A telephone number inside the ranges the ARCEP reserves for fiction (`config/build/fiction.yaml`).
     *
     * @param list<string> $prefixes six digits each, « 019900 »
     */
    public static function phoneFault(string $phone, array $prefixes): ?string
    {
        $digits = (string) preg_replace('/[\s.\-]/', '', $phone);
        if (str_starts_with($digits, '+33')) {
            $digits = '0'.substr($digits, 3);
        }
        if (1 === preg_match('/^0\d{9}$/', $digits)) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($digits, $prefix)) {
                    return null;
                }
            }
        }
        $shown = array_map(static fn (string $prefix): string => implode(' ', str_split($prefix, 2)), $prefixes);

        return \sprintf('Le téléphone « %s » n’est pas dans les tranches que l’Arcep réserve à la fiction (%s) : omets-le, ou prends-le dans ces tranches.', $phone, implode(', ', $shown));
    }

    /** A social or provident body named as fictitious: « (simulée) » or « (fictive) » (or their masculine). */
    public static function bodyFault(string $name): ?string
    {
        return 1 === preg_match('/\((simulée?|fictif|fictive)\)/iu', $name) ? null : \sprintf('L’organisme « %s » doit être nommé « (simulée) » ou « (fictive) » : aucun organisme réel.', $name);
    }

    /** The Luhn check (a SIREN or a SIRET that passes it may be a real one). */
    public static function luhn(string $digits): bool
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $position => $digit) {
            $value = (int) $digit;
            if (1 === $position % 2) {
                $value *= 2;
                if ($value > 9) {
                    $value -= 9;
                }
            }
            $sum += $value;
        }

        return 0 === $sum % 10;
    }
}
