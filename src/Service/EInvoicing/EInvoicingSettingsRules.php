<?php

declare(strict_types=1);

namespace App\Service\EInvoicing;

use App\Enum\EInvoicing\CompanySize;
use App\Service\Shared\DateValue;
use App\Service\Shared\FrenchFormat;

/**
 * The one reading of a dossier's e-invoicing settings (lot 6, step 6.3a, pure): a size among the two;
 * the day it enters the issuing and the day it enters the e-reporting, each left empty (the legal day
 * of the size) or a day no later than that legal day - an earlier one is an anticipation, which a PME
 * may choose (FAQ DGFiP 1.3, 5.2), a later one is refused; the simulated platform's name (60
 * characters at most) and its registration number (four capitals or digits). Faults under
 * `companySize`, `issuingFrom`, `eReportingFrom`, `platformName`, `platformNumber`.
 */
final class EInvoicingSettingsRules
{
    /**
     * @param string                               $issuingFrom    ISO, as Px:DateInput posts it; empty for the legal day
     * @param string                               $eReportingFrom idem
     * @param callable(CompanySize): ?EInvoicingCalendar $calendar the legal days of a size, null when the dated values are missing
     * @param array<string, string>                $errors         filled with the faults
     */
    public static function check(string $companySize, string $issuingFrom, string $eReportingFrom, string $platformName, string $platformNumber, callable $calendar, array &$errors): ?EInvoicingSettingsFields
    {
        $errors = [];
        $size = CompanySize::tryFrom(trim($companySize));
        if (null === $size) {
            $errors['companySize'] = 'Choisissez la taille de l’entreprise.';
        }
        $legal = null === $size ? null : $calendar($size);
        $issuing = self::day($issuingFrom, 'issuingFrom', $legal?->issuingFrom, $errors);
        $eReporting = self::day($eReportingFrom, 'eReportingFrom', $legal?->eReportingFrom, $errors);
        $name = trim($platformName);
        if ('' === $name) {
            $errors['platformName'] = 'La plateforme a un nom.';
        } elseif (mb_strlen($name) > 60) {
            $errors['platformName'] = '60 caractères au plus.';
        }
        $number = strtoupper(trim($platformNumber));
        if (1 !== preg_match('/^[A-Z0-9]{4}$/', $number)) {
            $errors['platformNumber'] = 'Quatre chiffres ou lettres : 0238.';
        }
        if ([] !== $errors || null === $size) {
            return null;
        }

        return new EInvoicingSettingsFields($size, $issuing, $eReporting, $name, $number);
    }

    /** An earlier day than the legal one: the company enters the reform ahead of its obligation. */
    public static function isAnticipation(?\DateTimeImmutable $day, \DateTimeImmutable $legal): bool
    {
        return null !== $day && $day < $legal;
    }

    /** @param array<string, string> $errors */
    private static function day(string $typed, string $field, ?\DateTimeImmutable $legal, array &$errors): ?\DateTimeImmutable
    {
        if ('' === trim($typed)) {
            return null;
        }
        $day = DateValue::parse($typed);
        if (null === $day) {
            $errors[$field] = 'Une date est attendue : JJ/MM/AAAA.';
        } elseif (null === $legal) {
            $errors[$field] = 'Le calendrier de la réforme n’est pas installé (paramètres réglementaires) : laissez la date vide.';
        } elseif ($day > $legal) {
            $errors[$field] = \sprintf('Au plus tard le %s, la date légale pour cette taille d’entreprise.', FrenchFormat::date($legal));
        }

        return $day;
    }
}
