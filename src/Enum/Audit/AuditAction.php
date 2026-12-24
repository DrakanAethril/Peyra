<?php

declare(strict_types=1);

namespace App\Enum\Audit;

/**
 * What a line of the audit trail records. One case per gesture, named by its domain; the label is
 * what the trail's reader shows. The dossier's gestures join it with their steps.
 */
enum AuditAction: string
{
    /** A millésime file installed by app:regulatory:sync: values added, superseded, kept. */
    case RegulatoryFileInstalled = 'regulatory.file_installed';

    /** A convention's file installed by app:regulatory:sync: its clauses, header and grid. */
    case AgreementFileInstalled = 'regulatory.agreement_installed';

    /** A dated value entered by an administrator under Paramètres réglementaires. */
    case RegulatoryValueAdded = 'regulatory.value_added';

    /** A dossier made by a command (app:demo:install, app:dev:dossiers); the library's gestures join at step 1.8. */
    case DossierCreated = 'dossier.created';

    /** The fiche société saved. */
    case DossierCompanyChanged = 'dossier.company_changed';

    /** The dossier's date moved by a teacher. */
    case DossierDateMoved = 'dossier.date_moved';

    /** Somebody opened the dossier: the journal of accesses (step 5.7), one line a person and half hour. */
    case DossierOpened = 'dossier.opened';

    /** A member's profile in a group's dossier given, changed or taken away by a teacher (step 1.7). */
    case MemberProfileChanged = 'dossier.member_profile_changed';

    /** A reference chart copied into a dossier's empty plan. */
    case ChartInstalled = 'accounting.chart_installed';

    /** An account added to a dossier's plan by hand. */
    case AccountCreated = 'accounting.account_created';

    /** An account of the plan changed (number, label, flags). */
    case AccountChanged = 'accounting.account_changed';

    /** An unused account taken out of the plan. */
    case AccountDeleted = 'accounting.account_deleted';

    /** A plan of accounts imported from a CSV file. */
    case ChartImported = 'accounting.chart_imported';

    /** A journal created. */
    case JournalCreated = 'accounting.journal_created';

    /** A journal changed (code, label, type, counterpart). */
    case JournalChanged = 'accounting.journal_changed';

    /** A journal deleted. */
    case JournalDeleted = 'accounting.journal_deleted';

    /** A third party created. */
    case ThirdPartyCreated = 'third_party.created';

    /** A third party changed (any field of its fiche). */
    case ThirdPartyChanged = 'third_party.changed';

    /** A third party deleted. */
    case ThirdPartyDeleted = 'third_party.deleted';

    /** A customer marked as a doubtful debt, or the marker taken off (step 2.7). */
    case ThirdPartyDoubtful = 'third_party.doubtful';

    /** Supplier invoices approved for payment, or the approval taken back (« bon à payer », step 2.7). */
    case PaymentApproved = 'banking.payment_approved';

    case PaymentApprovalWithdrawn = 'banking.payment_approval_withdrawn';

    /** Third parties imported from a CSV file. */
    case ThirdPartiesImported = 'third_party.imported';

    /** An entry saved to the brouillard. */
    case EntryDrafted = 'accounting.entry_drafted';

    /** An entry of the brouillard changed. */
    case EntryChanged = 'accounting.entry_changed';

    /** An entry of the brouillard deleted. */
    case EntryDiscarded = 'accounting.entry_discarded';

    /** An entry validated: numbered, never changed again. */
    case EntryValidated = 'accounting.entry_validated';

    /** A validated entry reversed by its inverse entry. */
    case EntryReversed = 'accounting.entry_reversed';

    /** An entry template created. */
    case EntryTemplateCreated = 'accounting.entry_template_created';

    /** An entry template changed. */
    case EntryTemplateChanged = 'accounting.entry_template_changed';

    /** An entry template deleted. */
    case EntryTemplateDeleted = 'accounting.entry_template_deleted';

    /** A subscription created. */
    case EntrySubscriptionCreated = 'accounting.entry_subscription_created';

    /** A subscription changed. */
    case EntrySubscriptionChanged = 'accounting.entry_subscription_changed';

    /** A subscription deleted. */
    case EntrySubscriptionDeleted = 'accounting.entry_subscription_deleted';

    /** A subscription's occurrences generated up to the dossier's date. */
    case EntrySubscriptionGenerated = 'accounting.entry_subscription_generated';

    /** Lines of an account lettered together, by hand or automatically (step 1.6). */
    case LinesLettered = 'accounting.lines_lettered';

    /** A lettering undone (« délettrer »). */
    case LinesUnlettered = 'accounting.lines_unlettered';

    /** A template's card changed: title, description, level, processes (step 1.8a). */
    case TemplateCardChanged = 'library.card_changed';

    /** A template shared with a colleague, its right changed, or the share taken back. */
    case TemplateShared = 'library.shared';

    case TemplateUnshared = 'library.unshared';

    /** A template deleted from the library, with its content (its trail stays). */
    case TemplateDeleted = 'library.deleted';

    /** A restore point asked for, by a person or before a return (step 1.8b). */
    case RestorePointPosed = 'restore.point_posed';

    /** The copy of a restore point stopped: the dossier is untouched. */
    case RestorePointFailed = 'restore.point_failed';

    /** A restore point deleted by a person. */
    case RestorePointDeleted = 'restore.point_deleted';

    /** The dossier taken back to one of its restore points. */
    case DossierRestored = 'restore.dossier_restored';

    /** A return to a restore point that stopped: the dossier stayed as it was. */
    case DossierRestorationFailed = 'restore.dossier_restoration_failed';

    /** A chunk of a construction « Avec Claude » received and accepted (conception § 17.5.1, step 10.6). */
    case BuildChunkReceived = 'build.chunk_received';

    /** A chunk of a construction installed into its template. */
    case BuildChunkInstalled = 'build.chunk_installed';

    /** A chunk whose installation failed: the template went back to the chunk's step point. */
    case BuildChunkFailed = 'build.chunk_failed';

    /** A construction's automatic check asked (« Terminer et contrôler », « Relancer le contrôle »; step 10.10). */
    case BuildCheckRequested = 'build.check_requested';

    /** A construction's automatic check ended, green or red. */
    case BuildChecked = 'build.checked';

    /** A construction published with its author's attestation: its template is an ordinary one. */
    case BuildPublished = 'build.published';

    /** A construction taken back before one of its chunks (conception § 17.5.5). */
    case BuildRewound = 'build.rewound';

    /** A construction abandoned: its template deleted with it. */
    case BuildAbandoned = 'build.abandoned';

    /** A construction started from a copy of a template, which it prolongs (conception § 17.5.7, step 10.10b). */
    case BuildProlonged = 'build.prolonged';

    /** A template handed out to students of a class (step 1.8c); each dossier made is a DossierCreated of its own. */
    case DistributionLaunched = 'distribution.launched';

    /** A dossier of a distribution whose copy stopped: nothing of it was kept. */
    case DistributionCopyFailed = 'distribution.copy_failed';

    /** A failed dossier of a distribution put back in the queue. */
    case DistributionCopyRetried = 'distribution.copy_retried';

    /** A distribution withdrawn by a teacher: its dossiers deleted (their trails stay). */
    case DistributionWithdrawn = 'distribution.withdrawn';

    /** An exam session prepared (lot 6, step 6.1a): its journal is the exam's own; this line outlives a deletion. */
    case ExamPrepared = 'exam.prepared';

    /** An exam session deleted before any start, with its distribution and its dossiers. */
    case ExamDeleted = 'exam.deleted';

    /** A candidate's start in their exam dossier (step 6.1b): from here the dossier is theirs alone, for their time. */
    case ExamStarted = 'exam.started';

    /** A candidate handed in their work (« Rendre mon travail »): the dossier is frozen. */
    case ExamSubmitted = 'exam.submitted';

    /** A candidate's time ran out: the dossier is frozen. */
    case ExamTimeUp = 'exam.time_up';

    /** An exam session closed (step 6.1d): the candidates who never started are written absent. */
    case ExamClosed = 'exam.closed';

    /** A frozen exam dossier copied into a working copy of its candidate (step 6.1f): the original stays frozen. */
    case ExamUnfrozen = 'exam.unfrozen';

    /** The establishment of the payroll set (headcount, work accident and mobility rates, working time; step 4.1). */
    case PayrollEstablishmentChanged = 'payroll.establishment_changed';

    /** A collecting body created, changed or deleted. */
    case PayrollBodyCreated = 'payroll.body_created';

    case PayrollBodyChanged = 'payroll.body_changed';

    case PayrollBodyDeleted = 'payroll.body_deleted';

    /** The standard plan de paie installed in an empty plan. */
    case PayrollPlanInstalled = 'payroll.plan_installed';

    /** An item of the plan de paie created, changed or deleted. */
    case PayrollItemCreated = 'payroll.item_created';

    case PayrollItemChanged = 'payroll.item_changed';

    case PayrollItemDeleted = 'payroll.item_deleted';

    /** An employee created, changed (their contract's terms from a day on included) or deleted (step 4.2a). */
    case EmployeeCreated = 'payroll.employee_created';

    case EmployeeChanged = 'payroll.employee_changed';

    case EmployeeDeleted = 'payroll.employee_deleted';

    /** A DPAE deposited on the simulated social portal and accepted (step 4.2b). */
    case HiringDeclared = 'payroll.hiring_declared';

    /** The information and prevention visit's day or an affiliation recorded (step 4.2b). */
    case HiringFormalitiesChanged = 'payroll.hiring_formalities_changed';

    /** An employee's exit recorded or changed, or cancelled (step 4.2c). */
    case EmployeeExitRecorded = 'payroll.employee_exit_recorded';

    case EmployeeExitCancelled = 'payroll.employee_exit_cancelled';

    /** A payslip validated (frozen), its validation cancelled, or sent to the employee - simulated (step 4.4b). */
    case PayslipValidated = 'payroll.payslip_validated';

    case PayslipCancelled = 'payroll.payslip_cancelled';

    case PayslipSent = 'payroll.payslip_sent';

    /** A month of pay closed, or reopened by a teacher (step 4.4b). */
    case PayrollMonthClosed = 'payroll.month_closed';

    case PayrollMonthReopened = 'payroll.month_reopened';

    /** A pièce deposited into the dossier, or its read data changed (step 2.1a). */
    case DocumentDeposited = 'document.deposited';

    case DocumentReadingChanged = 'document.reading_changed';

    /** The dossier's date a template's pièce arrives on, set by its mission (step 2.9a). */
    case DocumentArrivalScheduled = 'document.arrival_scheduled';

    /** A pièce made by the teacher's generator (step 2.1b). */
    case DocumentGenerated = 'document.generated';

    /** A pièce's entry proposed again from its read data, an anomaly reported on it, a pièce rejected (step 2.2a). */
    case DocumentProposalRebuilt = 'document.proposal_rebuilt';

    case DocumentAnomalyReported = 'document.anomaly_reported';

    case DocumentRejected = 'document.rejected';

    /** A pièce's entry written in the brouillard: the pièce is posted (step 2.2a). */
    case DocumentPosted = 'document.posted';

    /** An error slipped into a pièce of a template or taken back, its right proposal fixed, a doublon added or withdrawn (step 2.2b). */
    case DocumentErrorSlipped = 'document.error_slipped';

    case DocumentErrorRemoved = 'document.error_removed';

    case DocumentProposalFixed = 'document.proposal_fixed';

    case DocumentDuplicateAdded = 'document.duplicate_added';

    case DocumentDuplicateWithdrawn = 'document.duplicate_withdrawn';

    /** A pièce generated for a mission Claude wrote, taken back when `mission_update` replaces it (step 10.16b). */
    case DocumentWithdrawn = 'document.withdrawn';

    /** An article created, changed or deleted (step 2.3). */
    case ArticleCreated = 'inventory.article_created';

    case ArticleChanged = 'inventory.article_changed';

    case ArticleDeleted = 'inventory.article_deleted';

    /** A stock movement recorded by hand, or those a delivery note or a receipt made (step 2.5). */
    case StockMovementRecorded = 'inventory.stock_movement_recorded';

    /** A physical inventory opened, its counts saved, validated, deleted while in progress (step 2.5b). */
    case StockCountOpened = 'inventory.stock_count_opened';

    case StockCountSaved = 'inventory.stock_count_saved';

    case StockCountValidated = 'inventory.stock_count_validated';

    case StockCountDeleted = 'inventory.stock_count_deleted';

    /** A bank statement imported or deleted before any pointing; lines pointed or unpointed; a reconciliation validated or reopened; an assignment rule kept (step 2.6a). */
    case BankStatementImported = 'banking.statement_imported';

    case BankStatementDeleted = 'banking.statement_deleted';

    case BankLinesPointed = 'banking.lines_pointed';

    case BankLinesUnpointed = 'banking.lines_unpointed';

    case BankReconciliationValidated = 'banking.reconciliation_validated';

    case BankReconciliationReopened = 'banking.reconciliation_reopened';

    case BankRuleSaved = 'banking.rule_saved';

    case BankRuleDeleted = 'banking.rule_deleted';

    /** A payment recorded, deleted, lettered; cheques remitted; a bill handed to the bank (step 2.6b). */
    case PaymentRecorded = 'banking.payment_recorded';

    case PaymentDeleted = 'banking.payment_deleted';

    case PaymentLettered = 'banking.payment_lettered';

    case ChequesDeposited = 'banking.cheques_deposited';

    case BillRemitted = 'banking.bill_remitted';
    case BillDishonoured = 'banking.bill_dishonoured';

    /** A commercial document drafted, changed, deleted while a draft, validated, sent, transformed (step 2.3). */
    case SalesDocumentCreated = 'sales.document_created';

    case SalesDocumentChanged = 'sales.document_changed';

    case SalesDocumentDeleted = 'sales.document_deleted';

    case SalesDocumentValidated = 'sales.document_validated';

    case SalesDocumentSent = 'sales.document_sent';
    /** An invoicing document's entry written in the brouillard through the gateway (step 2.3b). */
    case SalesDocumentPosted = 'sales.document_posted';

    /** A mission of the library created (or duplicated), changed, given to a distribution (step 2.9a). */
    case MissionCreated = 'mission.created';

    case MissionChanged = 'mission.changed';

    /** A mission of the common library taken away by an administrator (step 12.4). */
    case MissionDeleted = 'mission.deleted';

    case MissionGiven = 'mission.given';

    /** A dossier brought to where a mission begins: its date and the months before (step 12.4), or not. */
    case MissionPrepared = 'mission.prepared';

    case MissionPreparationFailed = 'mission.preparation_failed';

    case MissionPreparationRetried = 'mission.preparation_retried';

    /** A mission's answer key recorded from the teacher's copy (step 2.9b). */
    case MissionAnswerKeyRecorded = 'mission.answer_key_recorded';
    case MissionAnswerKeyReviewed = 'mission.answer_key_reviewed';

    /** A task ticked or reopened by the student, a mission handed in (step 2.9b). */
    case MissionTaskDeclared = 'mission.task_declared';

    case MissionSubmitted = 'mission.submitted';

    /** A teacher's comment left from the follow-up, a pièce sent to the class (step 2.10). */
    case MissionCommentPosted = 'mission.comment_posted';

    case PieceDispatched = 'mission.piece_dispatched';

    /** A copy's positioning decided, a mission's correction published (step 2.11b). */
    case MissionAssessed = 'mission.assessed';

    case MissionCorrectionPublished = 'mission.correction_published';

    /** A Sage export deposited for a copy, its deposit made, a mission's deposits sent back to be read again (lot 8, step 8.3). */
    case SageDepositReceived = 'mission.sage_deposit_received';

    case SageDepositMade = 'mission.sage_deposit_made';

    case SageDepositsReimported = 'mission.sage_deposits_reimported';

    /** A correspondence of Sage imposed or given back to the rule for a mission (step 8.5). */
    case SageCorrespondenceDecided = 'mission.sage_correspondence_decided';

    case DocumentSent = 'document.sent';

    /** A fixed asset's fiche created (step 3.4). */
    case FixedAssetCreated = 'assets.fixed_asset_created';

    /** A fixed asset's fiche changed. */
    case FixedAssetChanged = 'assets.fixed_asset_changed';

    /** A fixed asset's fiche deleted. */
    case FixedAssetDeleted = 'assets.fixed_asset_deleted';

    /** A fixed asset sold or scrapped (its day, price, VAT, buyer). */
    case FixedAssetDisposed = 'assets.fixed_asset_disposed';

    /** A fixed asset's sale or scrapping taken back, before its entry. */
    case FixedAssetDisposalCancelled = 'assets.fixed_asset_disposal_cancelled';

    /** The analytic structure changed: an axis, a section, a key, an account's setting (lot 5, step 5.1). */
    case AnalyticStructureChanged = 'analytics.structure_changed';

    /** An analytic operation recorded (reventilation, charge supplétive, difference of incorporation). */
    case AnalyticMovementRecorded = 'analytics.movement_recorded';

    /** An analytic operation deleted. */
    case AnalyticMovementDeleted = 'analytics.movement_deleted';

    /** A cost study created, its hypotheses or its answers saved, or deleted (lot 5, step 5.2). */
    case CostStudyChanged = 'analytics.cost_study_changed';

    /** A budget created, its hypotheses or its answers saved, or deleted (lot 5, step 5.3). */
    case BudgetChanged = 'analytics.budget_changed';

    /** The dossier's VAT settings changed: regime, VAT on debits, deduction coefficient (lot 3, step 3.1a). */
    case VatSettingsChanged = 'tax.vat_settings_changed';

    /** A VAT return saved, or prepared (its lines, the period). */
    case VatReturnRecorded = 'tax.vat_return_recorded';

    /** A VAT return filed on the simulated tax portal, its acknowledgement (lot 3, step 3.2). */
    case VatReturnFiled = 'tax.vat_return_filed';

    /** The VAT due of a filed return paid on the simulated tax portal (télépaiement, step 3.2). */
    case VatReturnPaid = 'tax.vat_return_paid';

    /** The retreatments or the answers of the financial analysis saved (lot 5, step 5.4). */
    case FinancialAnalysisChanged = 'finance.analysis_changed';

    /** An investment study created, its hypotheses or answers saved, or deleted (lot 5, step 5.5). */
    case InvestmentStudyChanged = 'finance.investment_study_changed';

    /** The hypotheses of a cycle of the inventory work saved (lot 3, step 3.5). */
    case InventoryWorkChanged = 'closing.inventory_work_changed';

    /** A period closed - its brouillard validated -, or reopened by a teacher (lot 3, step 3.8). */
    case PeriodClosed = 'closing.period_closed';
    case PeriodReopened = 'closing.period_reopened';

    /** An exercise closed: its periods, its brouillard validated, the next exercise's à-nouveaux generated (lot 3, step 3.8). */
    case ExerciseClosed = 'closing.exercise_closed';

    /** The corporate tax of an exercise saved: lines of the 2058-A or 2058-C, deficits, capital, taxes of reference (lot 3, step 3.7a). */
    case CorporateTaxChanged = 'tax.corporate_tax_changed';

    /** Cases of the tax return (liasse 2050 to 2053, 2065) typed with their justification (lot 3, step 3.7b). */
    case LiasseChanged = 'tax.liasse_changed';

    /** The tax return filed on the simulated tax portal, its acknowledgement (lot 3, step 3.7b). */
    case LiasseFiled = 'tax.liasse_filed';

    /** A query of the Requêteur SQL saved with its result, or joined to a mission's task (lot 5, step 5.6). */
    case SqlQuerySaved = 'sql.query_saved';

    /** The dossier's e-invoicing settings changed: size, dates of entry, the simulated platform (lot 6, step 6.3a). */
    case EInvoicingSettingsChanged = 'einvoicing.settings_changed';

    /** An invoice deposited on the simulated approved platform: 200 Déposée (lot 6, step 6.3d). */
    case EInvoiceDeposited = 'einvoicing.deposited';

    /** An invoice the simulated platform rejected and kept with 213 Rejetée, at levels A and 0 (lot 6, step 6.3d). */
    case EInvoiceRejected = 'einvoicing.rejected';

    /** A status of an issued invoice's life cycle: the supplier's, a customer's answer, a teacher's by hand (lot 6, step 6.3e). */
    case EInvoiceStatusPosted = 'einvoicing.status_posted';

    /** A supplier's invoice the simulated platform made available to the dossier: 200 to 203 (lot 6, step 6.3f). */
    case EInvoiceReceived = 'einvoicing.received';

    /** The draft of an e-reporting's period saved: the categories chosen for its foreign purchases (lot 6, step 6.3h). */
    case EReportingPrepared = 'einvoicing.ereporting_prepared';

    /** A period's transactions transmitted to the simulated platform: 300 Déposée (lot 6, step 6.3h). */
    case EReportingFiled = 'einvoicing.ereporting_filed';

    /** A period's transmission the simulated platform rejected and kept with 301 Rejetée, at levels A and 0 (lot 6, step 6.3h). */
    case EReportingRejected = 'einvoicing.ereporting_rejected';

    /** A filing on the simulated social portal accepted: the DSN of a month, or an event reported (lot 13). */
    case SocialFilingAccepted = 'payroll.social_filing_accepted';

    /** A filing the simulated social portal rejected and kept so, at levels A and 0 (lot 13, step 13.1). */
    case SocialFilingRejected = 'payroll.social_filing_rejected';

    public function label(): string
    {
        return match ($this) {
            self::RegulatoryFileInstalled => 'Millésime réglementaire installé',
            self::AgreementFileInstalled => 'Convention collective installée',
            self::RegulatoryValueAdded => 'Valeur réglementaire datée ajoutée',
            self::DossierCreated => 'Dossier créé',
            self::DossierOpened => 'Dossier ouvert',
            self::DossierCompanyChanged => 'Fiche société modifiée',
            self::DossierDateMoved => 'Date du dossier changée',
            self::MemberProfileChanged => 'Profil d’un membre changé',
            self::ChartInstalled => 'Plan de comptes installé',
            self::AccountCreated => 'Compte créé',
            self::AccountChanged => 'Compte modifié',
            self::AccountDeleted => 'Compte supprimé',
            self::ChartImported => 'Plan de comptes importé',
            self::JournalCreated => 'Journal créé',
            self::JournalChanged => 'Journal modifié',
            self::JournalDeleted => 'Journal supprimé',
            self::ThirdPartyCreated => 'Tiers créé',
            self::ThirdPartyChanged => 'Tiers modifié',
            self::ThirdPartyDeleted => 'Tiers supprimé',
            self::ThirdPartyDoubtful => 'Créance douteuse',
            self::PaymentApproved => 'Bon à payer donné',
            self::PaymentApprovalWithdrawn => 'Bon à payer retiré',
            self::ThirdPartiesImported => 'Tiers importés',
            self::EntryDrafted => 'Écriture enregistrée au brouillard',
            self::EntryChanged => 'Écriture du brouillard modifiée',
            self::EntryDiscarded => 'Écriture du brouillard supprimée',
            self::EntryValidated => 'Écriture validée',
            self::EntryReversed => 'Écriture contrepassée',
            self::EntryTemplateCreated => 'Modèle d’écriture créé',
            self::EntryTemplateChanged => 'Modèle d’écriture modifié',
            self::EntryTemplateDeleted => 'Modèle d’écriture supprimé',
            self::EntrySubscriptionCreated => 'Abonnement créé',
            self::EntrySubscriptionChanged => 'Abonnement modifié',
            self::EntrySubscriptionDeleted => 'Abonnement supprimé',
            self::EntrySubscriptionGenerated => 'Écritures d’abonnement générées',
            self::LinesLettered => 'Lignes lettrées',
            self::LinesUnlettered => 'Lettrage défait',
            self::TemplateCardChanged => 'Fiche du modèle modifiée',
            self::TemplateShared => 'Modèle partagé',
            self::TemplateUnshared => 'Partage du modèle retiré',
            self::TemplateDeleted => 'Modèle supprimé',
            self::RestorePointPosed => 'Point de restauration posé',
            self::RestorePointFailed => 'Point de restauration en échec',
            self::RestorePointDeleted => 'Point de restauration supprimé',
            self::DossierRestored => 'Retour à un point de restauration',
            self::BuildChunkReceived => 'Morceau de construction reçu',
            self::BuildChunkInstalled => 'Morceau de construction installé',
            self::BuildChunkFailed => 'Morceau de construction en échec',
            self::BuildCheckRequested => 'Contrôle de la construction demandé',
            self::BuildChecked => 'Contrôle de la construction fait',
            self::BuildPublished => 'Construction publiée',
            self::BuildRewound => 'Construction revenue avant un morceau',
            self::BuildAbandoned => 'Construction abandonnée',
            self::BuildProlonged => 'Construction commencée par le prolongement d’un modèle',
            self::DossierRestorationFailed => 'Retour à un point en échec',
            self::DistributionLaunched => 'Modèle distribué',
            self::DistributionCopyFailed => 'Copie d’une distribution en échec',
            self::DistributionCopyRetried => 'Copie d’une distribution relancée',
            self::DistributionWithdrawn => 'Distribution retirée',
            self::ExamPrepared => 'Épreuve préparée',
            self::ExamDeleted => 'Épreuve supprimée',
            self::ExamStarted => 'Départ de l’épreuve',
            self::ExamSubmitted => 'Travail d’épreuve rendu',
            self::ExamTimeUp => 'Temps d’épreuve écoulé',
            self::ExamClosed => 'Épreuve close',
            self::ExamUnfrozen => 'Gel levé : copie de travail',
            self::PayrollEstablishmentChanged => 'Établissement de la paie modifié',
            self::PayrollBodyCreated => 'Organisme social créé',
            self::PayrollBodyChanged => 'Organisme social modifié',
            self::PayrollBodyDeleted => 'Organisme social supprimé',
            self::PayrollPlanInstalled => 'Plan de paie installé',
            self::PayrollItemCreated => 'Rubrique de paie créée',
            self::PayrollItemChanged => 'Rubrique de paie modifiée',
            self::PayrollItemDeleted => 'Rubrique de paie supprimée',
            self::EmployeeCreated => 'Salarié créé',
            self::EmployeeChanged => 'Salarié modifié',
            self::HiringDeclared => 'DPAE déposée',
            self::HiringFormalitiesChanged => 'Formalités d’embauche modifiées',
            self::EmployeeDeleted => 'Salarié supprimé',
            self::EmployeeExitRecorded => 'Sortie de salarié enregistrée',
            self::EmployeeExitCancelled => 'Sortie de salarié annulée',
            self::PayslipValidated => 'Bulletin de paie validé',
            self::PayslipCancelled => 'Validation d’un bulletin de paie annulée',
            self::PayslipSent => 'Bulletin de paie envoyé au salarié',
            self::PayrollMonthClosed => 'Mois de paie clos',
            self::PayrollMonthReopened => 'Mois de paie rouvert',
            self::DocumentDeposited => 'Pièce déposée',
            self::DocumentReadingChanged => 'Données lues d’une pièce modifiées',
            self::DocumentArrivalScheduled => 'Date d’arrivée d’une pièce réglée',
            self::DocumentGenerated => 'Pièce générée',
            self::DocumentProposalRebuilt => 'Écriture d’une pièce reprise depuis ses données lues',
            self::DocumentAnomalyReported => 'Anomalie signalée sur une pièce',
            self::DocumentRejected => 'Pièce rejetée',
            self::DocumentPosted => 'Pièce comptabilisée',
            self::DocumentErrorSlipped => 'Erreur glissée dans une pièce',
            self::DocumentErrorRemoved => 'Erreur retirée d’une pièce',
            self::DocumentProposalFixed => 'Écriture juste d’une pièce corrigée',
            self::DocumentDuplicateAdded => 'Doublon glissé',
            self::DocumentDuplicateWithdrawn => 'Doublon retiré',
            self::DocumentWithdrawn => 'Pièce de mission retirée',
            self::ArticleCreated => 'Article créé',
            self::ArticleChanged => 'Article modifié',
            self::ArticleDeleted => 'Article supprimé',
            self::StockMovementRecorded => 'Mouvement de stock enregistré',
            self::StockCountOpened => 'Inventaire physique ouvert',
            self::StockCountSaved => 'Comptages d’inventaire enregistrés',
            self::StockCountValidated => 'Inventaire physique validé',
            self::StockCountDeleted => 'Inventaire physique supprimé',
            self::BankStatementImported => 'Relevé bancaire importé',
            self::BankStatementDeleted => 'Relevé bancaire supprimé',
            self::BankLinesPointed => 'Lignes pointées',
            self::BankLinesUnpointed => 'Lignes dépointées',
            self::BankReconciliationValidated => 'Rapprochement validé',
            self::BankReconciliationReopened => 'Rapprochement rouvert',
            self::BankRuleSaved => 'Règle d’affectation enregistrée',
            self::BankRuleDeleted => 'Règle d’affectation supprimée',
            self::PaymentRecorded => 'Règlement enregistré',
            self::PaymentDeleted => 'Règlement supprimé',
            self::PaymentLettered => 'Règlement lettré',
            self::ChequesDeposited => 'Chèques remis en banque',
            self::BillRemitted => 'Effet remis à la banque',
            self::BillDishonoured => 'Effet impayé',
            self::SalesDocumentCreated => 'Document commercial créé',
            self::SalesDocumentChanged => 'Document commercial modifié',
            self::SalesDocumentDeleted => 'Brouillon de document commercial supprimé',
            self::SalesDocumentValidated => 'Document commercial validé',
            self::SalesDocumentSent => 'Document commercial envoyé',
            self::SalesDocumentPosted => 'Document commercial comptabilisé',
            self::MissionCreated => 'Mission créée',
            self::MissionChanged => 'Mission modifiée',
            self::MissionDeleted => 'Mission supprimée',
            self::MissionGiven => 'Mission donnée',
            self::MissionPrepared => 'Dossier préparé pour une mission',
            self::MissionPreparationFailed => 'Préparation d’un dossier en échec',
            self::MissionPreparationRetried => 'Préparation d’un dossier relancée',
            self::MissionAnswerKeyRecorded => 'Corrigé de mission enregistré',
            self::MissionAnswerKeyReviewed => 'Corrigé de mission relu',
            self::MissionTaskDeclared => 'Tâche de mission cochée ou rouverte',
            self::MissionSubmitted => 'Mission rendue',
            self::MissionCommentPosted => 'Commentaire de l’enseignant',
            self::MissionAssessed => 'Positionnement décidé',
            self::MissionCorrectionPublished => 'Correction publiée',
            self::SageDepositReceived => 'Export Sage déposé',
            self::SageDepositMade => 'Dépôt Sage fabriqué',
            self::SageDepositsReimported => 'Dépôts Sage réimportés',
            self::SageCorrespondenceDecided => 'Correspondance Sage décidée',
            self::PieceDispatched => 'Pièce envoyée à la classe',
            self::DocumentSent => 'Pièce reçue de l’enseignant',
            self::FixedAssetCreated => 'Immobilisation créée',
            self::FixedAssetChanged => 'Immobilisation modifiée',
            self::FixedAssetDeleted => 'Immobilisation supprimée',
            self::FixedAssetDisposed => 'Immobilisation cédée ou mise au rebut',
            self::FixedAssetDisposalCancelled => 'Cession annulée',
            self::AnalyticStructureChanged => 'Structure analytique modifiée',
            self::AnalyticMovementRecorded => 'Opération analytique enregistrée',
            self::AnalyticMovementDeleted => 'Opération analytique supprimée',
            self::CostStudyChanged => 'Étude de coûts modifiée',
            self::BudgetChanged => 'Budget modifié',
            self::VatSettingsChanged => 'Réglages de TVA modifiés',
            self::VatReturnRecorded => 'Déclaration de TVA enregistrée',
            self::VatReturnFiled => 'Déclaration de TVA déposée',
            self::VatReturnPaid => 'TVA télépayée',
            self::FinancialAnalysisChanged => 'Analyse financière modifiée',
            self::InvestmentStudyChanged => 'Étude d’investissement modifiée',
            self::InventoryWorkChanged => 'Travaux d’inventaire enregistrés',
            self::PeriodClosed => 'Période close',
            self::PeriodReopened => 'Période rouverte',
            self::ExerciseClosed => 'Exercice clos',
            self::CorporateTaxChanged => 'Impôt sur les sociétés enregistré',
            self::LiasseChanged => 'Liasse fiscale enregistrée',
            self::LiasseFiled => 'Liasse fiscale déposée',
            self::SqlQuerySaved => 'Requête SQL enregistrée',
            self::EInvoicingSettingsChanged => 'Réglages de la facture électronique modifiés',
            self::EInvoiceDeposited => 'Facture déposée sur la plateforme agréée',
            self::EInvoiceRejected => 'Facture rejetée par la plateforme agréée',
            self::EInvoiceStatusPosted => 'Statut d’une facture électronique',
            self::EInvoiceReceived => 'Facture reçue par la plateforme agréée',
            self::EReportingPrepared => 'Préparation de l’e-reporting enregistrée',
            self::EReportingFiled => 'E-reporting déposé',
            self::EReportingRejected => 'E-reporting rejeté par la plateforme agréée',
            self::SocialFilingAccepted => 'DSN ou signalement déposé',
            self::SocialFilingRejected => 'DSN ou signalement rejeté',
        };
    }
}
