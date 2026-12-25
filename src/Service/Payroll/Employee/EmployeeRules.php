<?php

declare(strict_types=1);

namespace App\Service\Payroll\Employee;

use App\Entity\Payroll\CollectiveAgreement;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Agreement\AgreementLevelChoices;
use App\Service\Payroll\Agreement\Clause\WorkingTimeForfaitsClause;
use App\Service\Shared\DateValue;
use App\Service\Shared\DecimalParseError;
use App\Service\Shared\DecimalParser;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * What makes an employee (step 4.2a), pure - the fiche and the demonstration's file go through it:
 *
 * - a matricule of 1 to 10 capitals or digits, the dossier's own; a name, a first name, a sex, a
 *   birth date before the hire; a NIR well formed and agreeing with the sex and the birth date, or
 *   nothing (Nir); a withholding rate from 0 to 100 % or nothing (the neutral rate);
 * - a contract: its type and the day of hire; a fixed-term contract its end and its ground, an
 *   apprenticeship its end and its diploma - the end after the hire; what a type does not name is
 *   dropped; a fixed-term contract may be seasonal, with the months of the seasons before (step 9D.4), and name
 *   the first term it was renewed from, or its minimum period (step 14.1);
 * - terms from a day on or after the hire: a job, a status (an apprentice is not « cadre »), the
 *   working time - full time works the establishment's collective monthly time, part time fewer
 *   hours, typed - and a base salary above zero; where the collective time is above the legal one (1979, step 9D.2), a full time
 *   works either, and part time starts below the legal one (L3123-1);
 * - an hour of hire (« 8h30 » becomes « 08:30 ») and a trial period as the contract writes it, or
 *   nothing - unless the assistance level asks the DPAE's fields (step 4.2b): then the birth place
 *   and the hour of hire are required.
 */
final class EmployeeRules
{
    /**
     * @param ?string                  $collectiveHours the establishment's monthly time (« 151.67 »), null when no establishment is set
     * @param callable(string): ?string $numberHolder    who else holds a matricule (their name), or null
     * @param bool                      $hiringFields    the DPAE's fields are required (Assistance::requiresHiringDeclarationFields())
     * @param ?CollectiveAgreement      $agreement       the dossier's agreement (lot 9): the level is one of its grid, and fills an empty classification; none, no level
     * @param ?WorkingTimeForfaitsClause $modalities     the agreement's modalities of the working time on the day the terms start (step 9C.1); none, no modality
     * @param ?string                    $legalHours     the full time at the legal duration, where the collective one is longer (OvertimeBandsClause::legalFullTime())
     * @param ?int                       $forfaitDays    the days a year of the forfait in days of the agreement (2216, step 9E.5), the most a contract may have; null, no forfait in days
     */
    public static function check(EmployeeDraft $draft, ?string $collectiveHours, callable $numberHolder, bool $hiringFields = false, ?CollectiveAgreement $agreement = null, ?WorkingTimeForfaitsClause $modalities = null, ?string $legalHours = null, ?int $forfaitDays = null): ?EmployeeFields
    {
        $draft->errors = [];
        foreach (['lastName', 'firstName', 'birthPlace', 'trialPeriod', 'nationality', 'street', 'postalCode', 'city', 'fixedTermReason', 'diploma', 'trainingCentre', 'jobTitle', 'classification'] as $field) {
            $draft->{$field} = trim((string) preg_replace('/\s+/u', ' ', (string) $draft->{$field}));
        }
        $draft->registrationNumber = mb_strtoupper((string) preg_replace('/\s+/u', '', $draft->registrationNumber));
        $draft->nir = Nir::normalize($draft->nir);

        if ('' === $draft->registrationNumber) {
            $draft->errors['registrationNumber'] = 'Indiquez le matricule du salarié.';
        } elseif (1 !== preg_match('/^[A-Z0-9]{1,10}$/', $draft->registrationNumber)) {
            $draft->errors['registrationNumber'] = 'Un matricule compte de 1 à 10 lettres ou chiffres, sans accent (S001).';
        } elseif (null !== ($holder = $numberHolder($draft->registrationNumber))) {
            $draft->errors['registrationNumber'] = \sprintf('Le matricule %s est déjà celui de %s.', $draft->registrationNumber, $holder);
        }
        self::text($draft, 'lastName', 80, 'Indiquez le nom du salarié.');
        self::text($draft, 'firstName', 80, 'Indiquez le prénom du salarié.');
        $sex = Sex::tryFrom($draft->sex);
        if (null === $sex) {
            $draft->errors['sex'] = 'Choisissez le sexe du salarié.';
        }
        $birthDate = self::date($draft, 'birthDate', 'Indiquez la date de naissance.');
        self::text($draft, 'birthPlace', 80, $hiringFields ? 'La DPAE indique le lieu de naissance.' : null);
        self::text($draft, 'nationality', 40, 'Indiquez la nationalité.');
        if ('' !== $draft->nir && null !== ($fault = Nir::fault($draft->nir, $sex, $birthDate))) {
            $draft->errors['nir'] = $fault;
        }
        self::text($draft, 'street', 120, null);
        self::text($draft, 'postalCode', 10, null);
        self::text($draft, 'city', 80, null);
        $withholding = self::withholding($draft);

        $type = ContractType::tryFrom($draft->contractType);
        if (null === $type) {
            $draft->errors['contractType'] = 'Choisissez le type de contrat.';
        }
        $hiredOn = self::date($draft, 'hiredOn', 'Indiquez la date d’entrée.');
        $hireTime = self::hireTime($draft, $hiringFields);
        self::text($draft, 'trialPeriod', 40, null);
        if (null !== $birthDate && null !== $hiredOn && $birthDate >= $hiredOn) {
            $draft->errors['birthDate'] = 'La date de naissance précède la date d’entrée.';
        }
        $endsOn = null;
        if (null !== $type && $type->hasEnd()) {
            $endsOn = self::date($draft, 'contractEndsOn', ContractType::FixedTerm === $type ? 'Un CDD indique sa date de fin.' : 'Un contrat d’apprentissage indique sa date de fin.');
            if (null !== $endsOn && null !== $hiredOn && $endsOn <= $hiredOn) {
                $draft->errors['contractEndsOn'] = 'La fin du contrat suit la date d’entrée.';
            }
        } else {
            $draft->contractEndsOn = '';
        }
        if (ContractType::FixedTerm === $type) {
            self::text($draft, 'fixedTermReason', 160, 'Un CDD indique son motif de recours (remplacement, accroissement temporaire d’activité…).');
        } else {
            $draft->fixedTermReason = '';
            $draft->seasonal = '';
        }
        $seasonMonths = self::seasonMonths($draft);
        $initialTerm = self::initialTerm($draft, $type, $hiredOn, $endsOn);
        if (ContractType::Apprenticeship === $type) {
            self::text($draft, 'diploma', 120, 'Indiquez le diplôme préparé.');
            self::text($draft, 'trainingCentre', 120, null);
        } else {
            $draft->diploma = '';
            $draft->trainingCentre = '';
        }

        $termsFrom = self::date($draft, 'termsFrom', 'Indiquez à compter de quel jour ces conditions s’appliquent.');
        if (null !== $termsFrom && null !== $hiredOn && $termsFrom < $hiredOn) {
            $draft->errors['termsFrom'] = 'Les conditions du contrat s’appliquent à compter de la date d’entrée au plus tôt.';
        }
        self::text($draft, 'jobTitle', 80, 'Indiquez l’emploi occupé.');
        $level = self::level($draft, $agreement);
        $modality = self::modality($draft, $modalities);
        self::text($draft, 'classification', 120, null);
        $executive = match ($draft->status) {
            'executive' => true,
            'non_executive' => false,
            default => null,
        };
        if (null === $executive) {
            $draft->errors['status'] = 'Choisissez le statut : cadre ou non-cadre.';
        } elseif ($executive && ContractType::Apprenticeship === $type) {
            $draft->errors['status'] = 'Un apprenti est non-cadre.';
        }
        $hours = self::hours($draft, $collectiveHours, $legalHours);
        $forfait = self::forfaitDays($draft, $forfaitDays);
        if (null === $draft->baseSalary) {
            $draft->errors['baseSalary'] = 'Indiquez le salaire de base mensuel.';
        } elseif ($draft->baseSalary <= 0) {
            $draft->errors['baseSalary'] = 'Un salaire de base est supérieur à zéro.';
        }

        if ([] !== $draft->errors || null === $sex || null === $birthDate || null === $type || null === $hiredOn || null === $termsFrom
            || null === $executive || null === $hours || null === $draft->baseSalary) {
            return null;
        }

        return new EmployeeFields(
            $draft->registrationNumber,
            $draft->lastName,
            $draft->firstName,
            $sex,
            $birthDate,
            self::orNull($draft->birthPlace),
            $draft->nationality,
            self::orNull($draft->nir),
            self::orNull($draft->street),
            self::orNull($draft->postalCode),
            self::orNull($draft->city),
            $withholding,
            $type,
            $hiredOn,
            $hireTime,
            self::orNull($draft->trialPeriod),
            $endsOn,
            self::orNull($draft->fixedTermReason),
            self::orNull($draft->diploma),
            self::orNull($draft->trainingCentre),
            $termsFrom,
            $draft->jobTitle,
            $draft->classification,
            $executive,
            $hours[0],
            $hours[1],
            Money::cents($draft->baseSalary),
            $level,
            $modality,
            $seasonMonths,
            $forfait,
            $initialTerm,
        );
    }

    /** The first term of a fixed-term contract, or its minimum period (step 14.1): none when nothing is typed, else after the hire and by its end. */
    private static function initialTerm(EmployeeDraft $draft, ?ContractType $type, ?\DateTimeImmutable $hiredOn, ?\DateTimeImmutable $endsOn): ?\DateTimeImmutable
    {
        if (ContractType::FixedTerm !== $type) {
            $draft->contractInitialTerm = '';
        }
        if ('' === trim($draft->contractInitialTerm)) {
            return null;
        }
        $term = self::date($draft, 'contractInitialTerm', '');
        if (null !== $term && ((null !== $hiredOn && $term < $hiredOn) || (null !== $endsOn && $term > $endsOn))) {
            $draft->errors['contractInitialTerm'] = 'Le terme initial se place entre la date d’entrée et la fin du contrat.';
        }

        return $term;
    }

    /** Null for a contract that is not seasonal, else the whole months of the seasons before, zero when nothing is typed. */
    private static function seasonMonths(EmployeeDraft $draft): ?int
    {
        $draft->seasonMonthsBefore = trim($draft->seasonMonthsBefore);
        if ('yes' !== $draft->seasonal) {
            $draft->seasonal = '';
            $draft->seasonMonthsBefore = '';

            return null;
        }
        if ('' !== $draft->seasonMonthsBefore && 1 !== preg_match('/^\d{1,3}$/', $draft->seasonMonthsBefore)) {
            $draft->errors['seasonMonthsBefore'] = 'Un nombre de mois entiers (4), ou rien pour une première saison.';
        }

        return (int) $draft->seasonMonthsBefore;
    }

    /** The level kept: none without an agreement, one of its grid with one; an empty classification takes the level's. */
    private static function level(EmployeeDraft $draft, ?CollectiveAgreement $agreement): ?string
    {
        $draft->agreementLevel = trim($draft->agreementLevel);
        if (null === $agreement || '' === $draft->agreementLevel) {
            $draft->agreementLevel = '';

            return null;
        }
        if (null === $agreement->getLevel($draft->agreementLevel)) {
            $draft->errors['agreementLevel'] = 'Ce niveau n’existe pas dans la grille de la convention.';

            return null;
        }
        if ('' === $draft->classification) {
            $draft->classification = AgreementLevelChoices::classification($agreement, $draft->agreementLevel) ?? '';
        }

        return $draft->agreementLevel;
    }

    /** The modality kept: none when the agreement has none on that day, one of its own otherwise. */
    private static function modality(EmployeeDraft $draft, ?WorkingTimeForfaitsClause $modalities): ?string
    {
        $draft->workingTimeModality = trim($draft->workingTimeModality);
        if (null === $modalities || '' === $draft->workingTimeModality) {
            $draft->workingTimeModality = '';

            return null;
        }
        if (null === $modalities->modality($draft->workingTimeModality)) {
            $draft->errors['workingTimeModality'] = 'Cette modalité n’existe pas dans la convention.';

            return null;
        }

        return $draft->workingTimeModality;
    }

    /**
     * The days a year of a forfait in days: none without an agreement that has one, else at most its days, for an executive who keeps
     * the establishment's hours (the payslip shows them).
     */
    private static function forfaitDays(EmployeeDraft $draft, ?int $most): ?int
    {
        $draft->forfaitDays = trim($draft->forfaitDays);
        if (null === $most || '' === $draft->forfaitDays) {
            $draft->forfaitDays = '';

            return null;
        }
        $days = 1 === preg_match('/^\d{1,3}$/', $draft->forfaitDays) ? (int) $draft->forfaitDays : 0;
        $error = match (true) {
            $days < 1 || $days > $most => \sprintf('De 1 à %d jours par an, ou rien pour un contrat en heures.', $most),
            'executive' !== $draft->status => 'Le forfait en jours de la convention est celui d’un cadre.',
            WorkingTime::PartTime->value === $draft->workingTime => 'Un forfait en jours garde l’horaire de l’établissement : temps plein, le nombre de jours dit le reste.',
            default => null,
        };
        if (null !== $error) {
            $draft->errors['forfaitDays'] = $error;

            return null;
        }

        return $days;
    }

    /** @return ?array{0: WorkingTime, 1: string} the working time and the monthly hours as an exact decimal text */
    private static function hours(EmployeeDraft $draft, ?string $collectiveHours, ?string $legalHours): ?array
    {
        $workingTime = WorkingTime::tryFrom($draft->workingTime);
        if (null === $workingTime) {
            $draft->errors['workingTime'] = 'Choisissez le temps de travail.';

            return null;
        }
        if (null === $collectiveHours) {
            $draft->errors['workingTime'] = 'Renseignez d’abord l’horaire collectif de l’établissement (Paramètres de paie › Établissement).';

            return null;
        }
        if (WorkingTime::FullTime === $workingTime && (null === $legalHours || '' === trim($draft->monthlyHours))) {
            $draft->monthlyHours = $collectiveHours;

            return [$workingTime, $collectiveHours];
        }
        if ('' === trim($draft->monthlyHours)) {
            $draft->errors['monthlyHours'] = 'Un temps partiel indique son horaire mensuel.';

            return null;
        }
        try {
            $hours = DecimalParser::parse($draft->monthlyHours);
        } catch (DecimalParseError $error) {
            $draft->errors['monthlyHours'] = $error->getMessage();

            return null;
        }
        if ($hours->strippedOfTrailingZeros()->getScale() > 2) {
            $draft->errors['monthlyHours'] = '2 décimales au plus.';

            return null;
        }
        if (WorkingTime::FullTime === $workingTime) {
            foreach ([$collectiveHours, $legalHours] as $fullTime) {
                if ($hours->isEqualTo($fullTime)) {
                    $draft->monthlyHours = $fullTime;

                    return [$workingTime, $fullTime];
                }
            }
            $draft->errors['monthlyHours'] = \sprintf('Un temps plein fait ici %s h par mois, l’horaire collectif, ou %s h, la durée légale.', str_replace('.', ',', $collectiveHours), str_replace('.', ',', $legalHours));

            return null;
        }
        if (!$hours->isPositive() || $hours->isGreaterThanOrEqualTo(BigDecimal::of($legalHours ?? $collectiveHours))) {
            $draft->errors['monthlyHours'] = null === $legalHours
                ? \sprintf('Un temps partiel travaille moins que l’horaire collectif (%s h par mois).', str_replace('.', ',', $collectiveHours))
                : \sprintf('Un temps partiel travaille moins que la durée légale (%s h par mois) ; à cet horaire, le salarié est à temps plein.', str_replace('.', ',', $legalHours));

            return null;
        }
        $text = (string) $hours->strippedOfTrailingZeros();
        $draft->monthlyHours = $text;

        return [$workingTime, $text];
    }

    /** « 8h », « 8h30 », « 8:30 », « 08:30 » → « 08:30 »; empty: null (required when the DPAE's fields are). */
    private static function hireTime(EmployeeDraft $draft, bool $required): ?string
    {
        $typed = mb_strtolower(trim($draft->hireTime));
        if ('' === $typed) {
            if ($required) {
                $draft->errors['hireTime'] = 'La DPAE indique l’heure d’embauche.';
            }

            return null;
        }
        if (1 !== preg_match('/^(\d{1,2})\s*[h:]\s*(\d{2})?$/', $typed, $match) || (int) $match[1] > 23 || (int) ($match[2] ?? '0') > 59) {
            $draft->errors['hireTime'] = 'Une heure s’écrit 08:30 ou 8h30.';

            return null;
        }
        $draft->hireTime = \sprintf('%02d:%02d', (int) $match[1], (int) ($match[2] ?? '0'));

        return $draft->hireTime;
    }

    private static function withholding(EmployeeDraft $draft): ?string
    {
        $typed = trim($draft->withholdingRate);
        if ('' === $typed) {
            return null;
        }
        try {
            $rate = DecimalParser::parse($typed);
        } catch (DecimalParseError $error) {
            $draft->errors['withholdingRate'] = $error->getMessage();

            return null;
        }
        if ($rate->isNegative() || $rate->isGreaterThan(100) || $rate->strippedOfTrailingZeros()->getScale() > 2) {
            $draft->errors['withholdingRate'] = 'Un taux de prélèvement est compris entre 0 et 100 %, deux décimales au plus ; laissez vide si aucun taux n’a été transmis.';

            return null;
        }

        return (string) $rate->strippedOfTrailingZeros();
    }

    private static function text(EmployeeDraft $draft, string $field, int $max, ?string $missing): void
    {
        $value = (string) $draft->{$field};
        if ('' === $value && null !== $missing) {
            $draft->errors[$field] = $missing;
        } elseif (mb_strlen($value) > $max) {
            $draft->errors[$field] = \sprintf('%d caractères au plus.', $max);
        }
    }

    private static function date(EmployeeDraft $draft, string $field, string $missing): ?\DateTimeImmutable
    {
        $text = trim((string) $draft->{$field});
        if ('' === $text) {
            $draft->errors[$field] = $missing;

            return null;
        }
        $date = DateValue::parse($text);
        if (null === $date) {
            $draft->errors[$field] = 'Cette date n’existe pas.';
        }

        return $date;
    }

    private static function orNull(string $text): ?string
    {
        return '' === $text ? null : $text;
    }
}
