<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * The closed list of what the simulated social portal finds in a filing (lot 13, § 3): R, the filing is rejected; A,
 * it is accepted and the report says it. The codes are Peyra's, never presented as official. R06 to R10, A02 to A06
 * and A08 come with the events reported (step 13.2).
 *
 * No SIRET-absent case: a dossier's company cannot be without one (CompanySheet).
 */
enum SocialAnomalyCode: string
{
    case NirMissing = 'R01';
    case NirShared = 'R02';
    case ActivityCodeMissing = 'R03';
    case WithholdingMismatch = 'R04';
    case TooLate = 'R05';
    case Late = 'A01';
    case AddressIncomplete = 'A07';

    public function isBlocking(): bool
    {
        return str_starts_with($this->value, 'R');
    }

    /** The deposit itself is late: said at the deposit and on what came of it, never of a month nobody filed (lot 13, § 5.3). */
    public function isAboutDelay(): bool
    {
        return self::Late === $this || self::TooLate === $this;
    }

    /** The rule, at level G: never the amount or the date the student has to find. */
    public function explanation(): string
    {
        return match ($this) {
            self::NirMissing => 'La DSN reconnaît chaque salarié à son numéro de sécurité sociale (NIR) : sans lui, les droits du mois ne sont rattachés à personne.',
            self::NirShared => 'Un numéro de sécurité sociale n’appartient qu’à une personne : l’un des deux est mal recopié.',
            self::ActivityCodeMissing => 'Le code APE (activité principale exercée) de l’établissement est obligatoire dans la DSN. L’Insee l’attribue à l’immatriculation.',
            self::WithholdingMismatch => 'Le prélèvement à la source est le net imposable du bulletin multiplié par le taux du salarié. Au-delà d’un euro d’écart, la DSN est rejetée : relisez la base et le montant de cette ligne du bulletin.',
            self::TooLate => 'Un mois de paie se déclare jusqu’à trois mois après son échéance.',
            self::Late => 'Une DSN déposée après l’échéance est reçue, mais l’employeur s’expose à une pénalité.',
            self::AddressIncomplete => 'Les organismes écrivent au salarié à l’adresse de la DSN : rue, code postal et ville.',
        };
    }

    public function correction(): ?SocialCorrection
    {
        return match ($this) {
            self::NirMissing, self::NirShared, self::AddressIncomplete => SocialCorrection::Employee,
            self::ActivityCodeMissing => SocialCorrection::Company,
            self::WithholdingMismatch => SocialCorrection::Payslip,
            self::TooLate, self::Late => null,
        };
    }
}
