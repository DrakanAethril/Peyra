<?php

declare(strict_types=1);

namespace App\Enum\Mission;

/**
 * What ticks a task of a mission on the student's side (step 2.9b): the student, with « Tâche
 * terminée », or - when it can be read simply in the dossier - what the student did. A detection
 * says « fait », never « juste » (design-ux.md A11): the answer key is not guessed by trying.
 */
enum MissionTaskCheck: string
{
    case Declared = 'declared';
    case Pieces = 'pieces';
    case Drafts = 'drafts';
    case Statements = 'statements';
    /** A query of the Requêteur SQL joined to the task (step 5.6): the one the correction compares by its result. */
    case Query = 'query';
    /** The e-invoicing tasks (lot 6, step 6.3j1, EInvoicingDetections): every thing awaiting the gesture had it, and there was one. */
    case EInvoiceDeposited = 'einvoice_deposited';
    case EInvoiceCancelled = 'einvoice_cancelled';
    case EInvoiceCollected = 'einvoice_collected';
    case EInvoiceAnswered = 'einvoice_answered';
    case EReportingFiled = 'ereporting_filed';
    /** The filings of the social portal (lot 13, step 13.5, SocialFilingDetections): the student had one accepted, and no rejection waits. */
    case DsnFiled = 'dsn_filed';
    case EventReported = 'event_reported';

    public function label(): string
    {
        return match ($this) {
            self::Declared => 'Cochée par l’étudiant (« Tâche terminée »)',
            self::Pieces => 'Toutes les pièces arrivées sont comptabilisées ou écartées',
            self::Drafts => 'Le brouillard est vide : plus aucune écriture à valider',
            self::Statements => 'Tous les relevés bancaires sont rapprochés',
            self::Query => 'Une requête SQL est jointe à la tâche (Requêteur SQL)',
            self::EInvoiceDeposited => 'Facture déposée sur la plateforme : toutes celles du champ de la facture électronique',
            self::EInvoiceCancelled => 'Facture rejetée ou refusée annulée par un avoir',
            self::EInvoiceCollected => 'Encaissement déclaré (statut 212) sur les factures à TVA sur les encaissements',
            self::EInvoiceAnswered => 'Facture reçue traitée : approuvée, refusée ou en litige',
            self::EReportingFiled => 'E-reporting déposé, aucun rejet laissé sans nouveau dépôt',
            self::DsnFiled => 'DSN du mois déposée et acceptée, aucun rejet laissé sans nouveau dépôt',
            self::EventReported => 'Signalement déposé et accepté (arrêt de travail, reprise, fin de contrat), aucun rejet laissé sans nouveau dépôt',
        };
    }

    /** What the student reads under a task the dossier ticks. */
    public function hint(): string
    {
        return match ($this) {
            self::Declared => '',
            self::Pieces => 'Cochée d’elle-même quand toutes les pièces arrivées sont comptabilisées ou écartées.',
            self::Drafts => 'Cochée d’elle-même quand plus aucune écriture n’attend au brouillard.',
            self::Statements => 'Cochée d’elle-même quand tous les relevés sont rapprochés.',
            self::Query => 'Cochée d’elle-même quand une requête du Requêteur SQL est jointe à cette tâche.',
            self::EInvoiceDeposited => 'Cochée d’elle-même quand toutes les factures émises depuis l’entrée dans la facture électronique, à des clients professionnels établis en France, sont déposées sur la plateforme.',
            self::EInvoiceCancelled => 'Cochée d’elle-même quand chaque facture rejetée ou refusée par la plateforme est annulée par son avoir d’annulation.',
            self::EInvoiceCollected => 'Cochée d’elle-même quand un encaissement est déclaré et qu’aucun règlement reçu ne reste à déclarer.',
            self::EInvoiceAnswered => 'Cochée d’elle-même quand chaque facture reçue par la plateforme est approuvée, refusée ou mise en litige.',
            self::EReportingFiled => 'Cochée d’elle-même quand une transmission d’e-reporting est déposée et qu’aucune période rejetée n’attend un nouveau dépôt.',
            self::DsnFiled => 'Cochée d’elle-même quand une DSN du mois est déposée et acceptée, et qu’aucun rejet n’attend un nouveau dépôt.',
            self::EventReported => 'Cochée d’elle-même quand un signalement est déposé et accepté, et qu’aucun rejet n’attend un nouveau dépôt.',
        };
    }

    /** The route of the screen the task is done on, null for a declared one. */
    public function route(): ?string
    {
        return match ($this) {
            self::Declared => null,
            self::Pieces => 'app_documents',
            self::Drafts => 'app_accounting_brouillard',
            self::Statements => 'app_bank_reconciliation',
            self::Query => 'app_sql_lab',
            self::EInvoiceDeposited, self::EInvoiceCancelled, self::EInvoiceCollected => 'app_einvoices_issued',
            self::EInvoiceAnswered => 'app_einvoices_received',
            self::EReportingFiled => 'app_einvoices_ereporting',
            self::DsnFiled => 'app_payroll_declarations',
            self::EventReported => 'app_payroll_declarations_events',
        };
    }

    /** The module the screen belongs to (MissionModule), to draw the link only where it is open. */
    public function module(): ?MissionModule
    {
        return match ($this) {
            self::Declared => null,
            self::Pieces => MissionModule::Documents,
            self::Drafts => MissionModule::Accounting,
            self::Statements => MissionModule::Bank,
            self::Query => null,
            self::EInvoiceDeposited, self::EInvoiceCancelled, self::EInvoiceCollected, self::EInvoiceAnswered, self::EReportingFiled => MissionModule::Documents,
            self::DsnFiled, self::EventReported => MissionModule::Payroll,
        };
    }
}
