<?php

declare(strict_types=1);

namespace App\Service\Shared\Assistance;

use App\Enum\Accounting\AssistanceLevel;

/**
 * What an assistance level shows, proposes and stops (design-ux.md §§ 3.2 and 3.4, the « Assistance »
 * column): the one place these decisions are written. Every screen and service that behaves
 * differently by level asks this object - never compares the level itself - so that a level means
 * the same thing everywhere. It changes what is proposed and what is stopped, never the layout.
 *
 * A pure value: `Assistance::at($level)`, the level being the one AssistanceLevels resolves for a
 * dossier and the person working in it.
 */
final readonly class Assistance
{
    private function __construct(public AssistanceLevel $level)
    {
    }

    public static function at(AssistanceLevel $level): self
    {
        return new self($level);
    }

    /** The controls of an entry run (G, B, A); at level 0 only what is refused at every level remains (balance, closed period). */
    public function runsControls(): bool
    {
        return AssistanceLevel::None !== $this->level;
    }

    /**
     * A control stops (G and B) rather than warns (A): the entry does not reach the brouillard, a
     * draft it stops cannot be ticked for validation, a lettering selection must balance.
     */
    public function blocks(): bool
    {
        return AssistanceLevel::Guided === $this->level || AssistanceLevel::Blocking === $this->level;
    }

    /** Lettering may leave a selection unbalanced, as a partial (A and 0). */
    public function allowsPartialLettering(): bool
    {
        return !$this->blocks();
    }

    /** Lettering opens on the automatic proposal by amount (G), to be confirmed. */
    public function proposesLettering(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * The guided entry (Saisie › guidée) is offered at G and B, hidden at A and 0 « sauf réglage de la
     * mission » (`$mission`, step 2.9a); a teacher, who prepares what the students will use, always has it.
     */
    public function opensGuidedEntry(bool $teacher, bool $mission = false): bool
    {
        return $teacher || $mission || $this->blocks();
    }

    /** An account number that subdivides no account of the reference chart is refused (G and B: « numéro hors PCG refusé »). */
    public function refusesAccountOutsideChart(): bool
    {
        return $this->blocks();
    }

    /** Such a number is at least signalled (G, B, A); level 0 says nothing. */
    public function signalsAccountOutsideChart(): bool
    {
        return $this->runsControls();
    }

    /** The employee's fiche requires what the DPAE declares - birth place, hour of hire (G and B: « champs obligatoires de la DPAE »). */
    public function requiresHiringDeclarationFields(): bool
    {
        return $this->blocks();
    }

    /**
     * The fiche refuses a trial period the collective agreement does not allow for the category of the level (G and B,
     * as it requires the DPAE's fields; lot 9, step 9A.12), and an exit before the end of its notice, saved, is said as a
     * fault (step 12.1: an employee may be released from it): elsewhere it is saved, and a copy may be corrected for it.
     */
    public function refusesAgreementFaults(): bool
    {
        return $this->blocks();
    }

    /** Such a trial period or notice, saved, is said as a warning (A); level 0 says nothing. */
    public function signalsAgreementFaults(): bool
    {
        return AssistanceLevel::Warnings === $this->level;
    }

    /** A simulated portal explains each motive of a rejection (G); elsewhere the motive alone is given, as the real portals do. */
    public function explainsPortalRejections(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * The payslip is calculated by the tool from the elements of the month the student enters (G, B and
     * A; review 4.7 of lot 4); at level 0 its base, rate and amount cells are the student's to type, shown
     * empty until typed, and the tool's calculation serves the correction (design-ux.md §§ 3.2 and 4.7).
     */
    public function calculatesPayslip(): bool
    {
        return AssistanceLevel::None !== $this->level;
    }

    /**
     * A calculated payslip carries its « Contrôles » card (PayslipControls: the minimum, the ceiling, the
     * general reduction, the values typed that differ from the calculation), its faults said (G, B, A).
     */
    public function controlsPayslip(): bool
    {
        return AssistanceLevel::None !== $this->level;
    }

    /** A fault of the payslip's controls stops its validation (B); elsewhere it is signalled. */
    public function blocksPayslipControls(): bool
    {
        return AssistanceLevel::Blocking === $this->level;
    }

    /** The payslip starts with no line: the student adds each rubrique (Inser) and may remove any (0). */
    public function startsPayslipEmpty(): bool
    {
        return AssistanceLevel::None === $this->level;
    }

    /** A receipt that differs from what its order left to receive is flagged (G: « écart de quantité signalé »). */
    public function flagsQuantityGaps(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * A new stock movement shows, before it is recorded, the unit cost its article's next exit goes
     * out at - the CMUP, the month's, the oldest lot's (G: « valorisation calculée »); elsewhere the
     * student values the exit and reads the engine's value once it is recorded.
     */
    public function showsStockValuation(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /** A gap a physical inventory finds is justified before the inventory is validated (G and B: « écart à justifier avant validation »). */
    public function requiresStockGapReason(): bool
    {
        return $this->blocks();
    }

    /** The reconciliation proposes the statement's lines and the entries of the same amount within three days, to confirm (G: « pointage proposé à confirmer »). */
    public function proposesBankPointing(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * A statement line without its entry gets the account, journal and counterpart of its assignment
     * rule in the panel (G and B); at A and 0 the student chooses the account (« Saisir moi-même »).
     */
    public function proposesBankEntry(): bool
    {
        return $this->blocks();
    }

    /**
     * A reconciliation that does not fall right - a line of the statement neither pointed nor posted -
     * is refused (G and B), warned about (A), validated without a word (0).
     */
    public function blocksReconciliationGaps(): bool
    {
        return $this->blocks();
    }

    public function signalsReconciliationGaps(): bool
    {
        return $this->runsControls();
    }

    /** The payment form ticks the invoice whose amount or number the payment carries (G: « affectation proposée par montant et référence »). */
    public function proposesPaymentAllocation(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /** The payment proposal ticks the approved invoices due by its day (G: « sélection proposée »). */
    public function proposesPaymentSelection(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * A supplier whose account carries a payment or a credit note settling no invoice is not paid again
     * by the proposal (G and B: « refus d'un double paiement »); at A it is signalled, at 0 nothing is said.
     */
    public function refusesDoublePayment(): bool
    {
        return $this->blocks();
    }

    public function signalsDoublePayment(): bool
    {
        return $this->runsControls();
    }

    /**
     * The fixed asset's fiche shows its depreciation plan calculated (design-ux.md § 3.2,
     * « Immobilisations » - G : plan calculé); at « Aucun filet » the student draws it up alone.
     */
    public function calculatesDepreciationPlan(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /**
     * Each cycle of the inventory work shows what its hypotheses come to and proposes its entry (G, B
     * and A; lot 3, « Chaque assistant d'inventaire propose ses écritures »); at « Aucun filet » the
     * student computes and enters them alone, and the assistant serves the teacher's correction.
     */
    public function calculatesInventory(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /**
     * The tables of a cost study are calculated by the tool from the hypotheses the student sets
     * (G, B and A; design-ux.md § 3.2, « Coûts complets »); at « Aucun filet » they are the student's
     * to fill, cell by cell, and the tool's calculation is shown to the teacher beside their figures.
     * The budgets' tables follow the same rule (step 5.3).
     */
    public function calculatesCostTables(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /**
     * The VAT return (design-ux.md § 3.2, « CA3 »): computed from the books at G, « à contrôler »; typed by
     * the student at B, A and 0. A teacher always sees the calculation, beside what was typed. Where it is
     * hidden, no screen writes an amount that gives it back (step 11.2b): the cadrage, the liquidation and
     * the portal say that there is a gap and where to look.
     */
    public function calculatesVatReturn(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::Guided === $this->level;
    }

    /** The VAT preparatory state (bases and taxes read from the entries) is shown but at 0, where the student works from the books. */
    public function showsVatPreparation(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /** Entries of the period still in the brouillard stop the return from being prepared (G and B). */
    public function blocksVatReturnOnDrafts(): bool
    {
        return $this->blocks();
    }

    /** The cadrage with the books is shown but at 0, where the return is checked once filed (design-ux.md § 3.4, CA3). */
    public function showsVatReconciliation(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /** A cadrage gap stops the return from being prepared (G and B); at A it is a warning. */
    public function blocksVatReturnOnGaps(): bool
    {
        return $this->blocks();
    }

    /**
     * The 2058-A and 2058-C (step 3.7a; design-ux.md § 3.2, « Résultat fiscal et IS » - G : tableau de passage
     * prérempli des charges évidentes): at G the lines Peyra reads in the books are filled from them, the
     * others typed; at B, A and 0 every line is typed.
     */
    public function prefillsTaxResult(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /** What the books say beside each line typed, and the gap: shown but at 0; a teacher always sees it. */
    public function showsTaxResultChecks(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /** A gap with the books stops the corporate tax's entry and its balance (G and B); at A it is a warning. */
    public function blocksTaxResultOnGaps(): bool
    {
        return $this->blocks();
    }

    /**
     * The tax, the instalments and the balance worked out from the fiscal result, and their entries proposed
     * (G, B and A); at « Aucun filet » the student works them out and enters them alone, under the pièces the
     * screen names. A teacher always sees the calculation.
     */
    public function calculatesCorporateTax(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /**
     * The tax return (step 3.7b; design-ux.md § 3.2, « Liasse fiscale »): its cases are fed from the books
     * at G, B and A, each one modifiable with a justification; at « Aucun filet » the student fills them
     * all, and the teacher corrects by comparison.
     */
    public function feedsLiasse(): bool
    {
        return AssistanceLevel::None !== $this->level;
    }

    /** The books beside each case, the gaps and the coherence controls between the tables: shown but at 0; a teacher always sees them. */
    public function showsLiasseChecks(bool $teacher): bool
    {
        return $teacher || AssistanceLevel::None !== $this->level;
    }

    /** A coherence control that fails stops « Télédéclarer » (G and B, « B : incohérence bloquante »); at A it is a warning. */
    public function blocksLiasseOnIncoherence(): bool
    {
        return $this->blocks();
    }

    /** The coherence controls of Système d'information explain what each looks for at G (design-ux.md § 3.2 « Contrôles d'anomalies »). */
    public function explainsAnomalies(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * The controls before closing a period or the exercise (design-ux.md §§ 3.2 and 4.8: brouillard, bank
     * reconciled, VAT, payroll, suspense accounts, lettering, inventory, corporate tax) run at G, B and A;
     * at « Aucun filet » only what is refused at every level remains (step 3.8).
     */
    public function runsClosingControls(): bool
    {
        return AssistanceLevel::None !== $this->level;
    }

    /** A failed control before closing stops it (G and B); at A it is a warning. */
    public function blocksClosingControls(): bool
    {
        return $this->blocks();
    }

    /** Each control before closing says why it matters (G). */
    public function explainsClosingControls(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * Before a deposit, the simulated e-invoicing platform plays its controls and sends nothing while one
     * fails (G and B, lot 6 step 6.3d); at A and 0 the invoice leaves and a failure is kept as a status
     * 213 Rejetée the student has to deal with.
     */
    public function previewsPlatformRejections(): bool
    {
        return $this->blocks();
    }

    /**
     * Before a deposit, the simulated social portal lists what it would find in the filing, and sends nothing while an
     * anomaly blocks it (G and B, lot 13); at A and 0 nothing is said before, the filing leaves and a rejection is kept.
     */
    public function previewsSocialAnomalies(): bool
    {
        return $this->blocks();
    }

    /**
     * The technical file of a filing is shown before its deposit too, without a download (G and B, lot 13 § 4.4); after it,
     * every level reads the file of what was filed.
     */
    public function previewsSocialFile(): bool
    {
        return $this->blocks();
    }

    /** Each block of that file says what it is for (G). */
    public function explainsSocialFile(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /** An anomaly of the social portal carries a link to the screen that corrects it (G, B and A, lot 13); at 0 the student finds it. */
    public function linksSocialCorrections(): bool
    {
        return $this->runsControls();
    }

    /** Each status of an electronic invoice's life cycle carries its definition (G). */
    public function explainsLifecycleStatuses(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }

    /**
     * A payment allocated to an invoice whose VAT is due on receipt proposes its status 212 Encaissée, its day and its
     * amounts by rate (G and B, lot 6 step 6.3e); at A and 0 they are typed.
     */
    public function proposesPaymentStatus(): bool
    {
        return $this->blocks();
    }

    /** Such an invoice is listed « encaissement à déclarer » until its payments are declared (G, B and A); at 0, nothing says it. */
    public function listsPaymentsToDeclare(): bool
    {
        return $this->runsControls();
    }

    /** Each line of an e-reporting's preparation says where it comes from and why it is there (G, lot 6 step 6.3h). */
    public function explainsEReportingLines(): bool
    {
        return AssistanceLevel::Guided === $this->level;
    }
}
