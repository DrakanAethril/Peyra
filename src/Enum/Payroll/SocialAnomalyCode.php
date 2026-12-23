<?php

declare(strict_types=1);

namespace App\Enum\Payroll;

/**
 * The closed list of what the simulated social portal finds in a filing (lot 13, § 3): R, the filing is rejected; A,
 * it is accepted and the report says it. The codes are Peyra's, never presented as official. R06 to R10, A05, A06 and
 * A08 are the events' (step 13.2); A02 to A04 compare the DSN of a month with the events reported.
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
    case LastWorkedAfterDeposit = 'R06';
    case LastWorkedBeforeContract = 'R07';
    case LeaveEndsBeforeItStarts = 'R08';
    case ReturnBeforeLeave = 'R09';
    case InterviewUndated = 'R10';
    case Late = 'A01';
    case SickLeaveUnreported = 'A02';
    case SickLeaveDatesDiffer = 'A03';
    case ExitUnreported = 'A04';
    case EventLate = 'A05';
    case LastWorkedIncoherent = 'A06';
    case AddressIncomplete = 'A07';
    case PreviousPayMissing = 'A08';

    public function isBlocking(): bool
    {
        return str_starts_with($this->value, 'R');
    }

    /** The deposit itself is late: said at the deposit and on what came of it, never of a month nobody filed (lot 13, § 5.3). */
    public function isAboutDelay(): bool
    {
        return self::Late === $this || self::TooLate === $this || self::EventLate === $this;
    }

    /** The month declares an event nobody reported, or otherwise than reported: not said of a month whose due date is gone (lot 13, § 5.3). */
    public function isAboutEvents(): bool
    {
        return \in_array($this, [self::SickLeaveUnreported, self::SickLeaveDatesDiffer, self::ExitUnreported], true);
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
            self::LastWorkedAfterDeposit => 'Un signalement déclare ce qui a eu lieu : le dernier jour travaillé ne peut pas suivre le jour du dépôt.',
            self::LastWorkedBeforeContract => 'Un arrêt suspend un contrat en cours : le dernier jour travaillé tombe pendant le contrat.',
            self::LeaveEndsBeforeItStarts => 'La fin prévue est le dernier jour de l’arrêt prescrit : elle vient après son début.',
            self::ReturnBeforeLeave => 'La reprise est le premier jour où le salarié travaille de nouveau : elle suit le dernier jour travaillé avant l’arrêt.',
            self::InterviewUndated => 'Un licenciement s’engage par un entretien préalable. Le signalement donne sa date, qui précède la fin du contrat.',
            self::Late => 'Une DSN déposée après l’échéance est reçue, mais l’employeur s’expose à une pénalité.',
            self::SickLeaveUnreported => 'Un arrêt de travail se signale dès que l’employeur l’apprend, sans attendre la DSN du mois : la CPAM calcule les indemnités journalières avec ce signalement.',
            self::SickLeaveDatesDiffer => 'La DSN du mois répète l’arrêt et la reprise signalés : le bulletin et le signalement portent les mêmes jours.',
            self::ExitUnreported => 'Une fin de contrat se signale dans les jours ouvrés qui la suivent, en plus de la DSN du mois : le salarié en a besoin pour ses droits au chômage.',
            self::EventLate => 'Un événement se signale dans un délai compté en jours ouvrés. En retard, le signalement est reçu, mais les droits du salarié attendent.',
            self::LastWorkedIncoherent => 'Le dernier jour travaillé est la veille du premier jour de l’arrêt, même un jour férié ; c’est le jour même si le salarié a travaillé ce jour-là.',
            self::PreviousPayMissing => 'Un signalement de fin de contrat porte les salaires du dernier mois et du mois d’avant. Celui d’avant n’a pas de bulletin validé dans ce dossier.',
            self::AddressIncomplete => 'Les organismes écrivent au salarié à l’adresse de la DSN : rue, code postal et ville.',
        };
    }

    public function correction(): ?SocialCorrection
    {
        return match ($this) {
            self::NirMissing, self::NirShared, self::AddressIncomplete => SocialCorrection::Employee,
            self::ActivityCodeMissing => SocialCorrection::Company,
            self::WithholdingMismatch => SocialCorrection::Payslip,
            self::SickLeaveUnreported, self::SickLeaveDatesDiffer, self::ExitUnreported => SocialCorrection::Reports,
            self::LastWorkedAfterDeposit, self::LastWorkedBeforeContract, self::LeaveEndsBeforeItStarts, self::ReturnBeforeLeave, self::InterviewUndated, self::LastWorkedIncoherent => SocialCorrection::Report,
            self::TooLate, self::Late, self::EventLate, self::PreviousPayMissing => null,
        };
    }
}
