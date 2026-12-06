<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceResponseDelivery;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Document\DocumentRepository;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\EInvoicing\EInvoiceResponseDeliveryRepository;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\Cii\CiiCodes;
use App\Service\EInvoicing\Cii\CiiInvoiceFromSales;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\EInvoicing\Cii\CiiInvoiceWriter;
use App\Service\EInvoicing\Cii\CiiRules;
use App\Service\EInvoicing\Cii\CiiSchema;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\Mission\CurrentMission;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Sales\SalesDocuments;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Shared\Storage\DossierFiles;
use Brick\Math\BigDecimal;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the simulated approved platform (lot 6, step 6.3d; « Rien ne sort »: it plays the
 * issuer's platform, the receiver's and the public portal, inside Peyra, on the dossier's date).
 *
 * « Déposer sur la plateforme »: a validated invoice, credit note or deposit invoice of the dossier
 * becomes its CII XML (6.3b) and its Factur-X (6.3c), checked by PlatformControls. A refusal keeps
 * nothing at any level. A rejection keeps nothing where the level previews it (G and B); at A and 0
 * the invoice leaves and is kept with 213 Rejetée and its motive. Accepted: 200 Déposée, then 201, 202
 * and 203 the same day of the dossier. One deposit per invoice, under a lock on the dossier's row (two
 * tabs, two invoices numbering their flows at once); the trail says it. Runs inside the dossier's
 * context; flushes.
 *
 * The life cycle (step 6.3e): the customers' answers a mission programs are written when the dossier's
 * date reaches them - at the deposit and at each move of the date (deliverDueResponses(), idempotent,
 * by the journal EInvoiceResponseDelivery); the supplier's statuses, 209 Complétée and 212 Encaissée
 * (its amounts by rate, never on an invoice whose VAT is due on the debit); a buyer's status a teacher
 * sets by hand, signed with their name; the internal credit note that cancels an invoice refused or
 * rejected. Every status goes through LifecycleRules, under a lock on its invoice.
 *
 * The reception (step 6.3f): a supplier's Factur-X pièce is made available on its day of arrival, with
 * 200 to 203 that day - never in a template, which only prepares it: in a student's, a group's or an
 * answer key's dossier, when the dossier is made, when a pièce is sent to it and when its date moves
 * (receiveDue(), idempotent).
 */
final readonly class EInvoicePlatform
{
    public function __construct(
        private EInvoiceRepository $einvoices,
        private EInvoiceStatusRepository $statuses,
        private ThirdPartyRepository $thirdParties,
        private CiiInvoiceFromSales $cii,
        private CiiSchema $schema,
        private CiiCodes $codes,
        private LifecycleCodes $lifecycle,
        private RegulatoryReader $regulatory,
        private EInvoicingSettingsSheet $settings,
        private AssistanceLevels $levels,
        private SalesDocuments $documents,
        private PdfRenderer $renderer,
        private DossierFiles $files,
        private AuditTrail $audit,
        private EntityManagerInterface $entityManager,
        private EInvoiceResponseDeliveryRepository $deliveries,
        private SalesDocumentRepository $salesDocuments,
        private CurrentMission $missions,
        private DossierContext $context,
        private DocumentRepository $pieces,
    ) {
    }

    public function ofSalesDocument(SalesDocument $document): ?EInvoice
    {
        return $this->einvoices->findOfSalesDocument($document);
    }

    public function issued(Dossier $dossier, string $number): ?EInvoice
    {
        return $this->einvoices->findIssued($dossier, $number);
    }

    /** @return list<EInvoiceStatus> in the order they were set */
    public function statusesOf(EInvoice $einvoice): array
    {
        return $this->statuses->findOfInvoice($einvoice);
    }

    /** The latest status of an invoice; null for none (never, once deposited). */
    public function latestOf(EInvoice $einvoice): ?EInvoiceStatus
    {
        $statuses = $this->statusesOf($einvoice);

        return [] === $statuses ? null : $statuses[\count($statuses) - 1];
    }

    public function definition(LifecycleStatus $status): string
    {
        return $this->lifecycle->definition($status);
    }

    /** @param \DateTimeImmutable $at the real time of the deposit, which a mission's programmed answers read */
    public function deposit(SalesDocument $document, User|string $by, \DateTimeImmutable $at): DepositOutcome
    {
        $dossier = $document->getDossier();
        $number = $document->getNumber();
        if ($document->isDraft() || null === $number || !$document->getType()->isInvoicing() || $document->getType()->isPurchase()) {
            throw new \LogicException('Only a validated invoice, credit note or deposit invoice of a sale is deposited.');
        }
        $already = $this->einvoices->findOfSalesDocument($document);
        if (null !== $already) {
            return DepositOutcome::refused(self::alreadyDeposited($already));
        }
        $check = $this->check($document);
        $xml = $check['xml'];
        $invoice = $check['invoice'];
        $verdict = $check['verdict'];
        if (null !== $verdict->refusal) {
            return DepositOutcome::refused($verdict->refusal);
        }
        if ($verdict->isDuplicate() || ([] !== $verdict->faults && Assistance::at($this->levels->for($dossier))->previewsPlatformRejections())) {
            return DepositOutcome::stopped($verdict->faults);
        }
        $pdf = $this->renderer->renderFacturX('sales/pdf/document.pdf.html.twig', $this->documents->paper($document), $xml);
        $on = $dossier->getDossierDate();
        $actor = $by instanceof User ? $by : null;

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($dossier, LockMode::PESSIMISTIC_WRITE);
            $already = $this->einvoices->findOfSalesDocument($document);
            if (null !== $already) {
                $connection->rollBack();

                return DepositOutcome::refused(self::alreadyDeposited($already));
            }
            $year = (int) $on->format('Y');
            $flow = \sprintf('FX-%d-%06d', $year, $this->einvoices->countFlows($dossier, $year) + 1);
            $key = $this->files->storeContents((int) $dossier->getId(), 'einvoices', 'pdf', $pdf);
            $einvoice = EInvoice::issued($document, $number, $invoice->issueDate ?? $document->getDate(), $invoice->seller->siren ?? '', $invoice->buyer->siren, $xml, $key, $flow, $on, $actor, $at);
            $this->entityManager->persist($einvoice);
            if ([] === $verdict->faults) {
                foreach ([LifecycleStatus::Deposited, ...$this->lifecycle->table()->automatic] as $status) {
                    $this->entityManager->persist(new EInvoiceStatus($einvoice, $status, $on, StatusEmitter::Platform));
                }
                $this->audit->inDossier($dossier, AuditAction::EInvoiceDeposited, $by, \sprintf('Facture %s déposée sur la plateforme agréée (flux %s)', $number, $flow), ['document' => $document->getId(), 'flow' => $flow]);
                $this->entityManager->flush();
                $this->deliverDueResponses($dossier);
            } else {
                $this->entityManager->persist(new EInvoiceStatus($einvoice, LifecycleStatus::Rejected, $on, StatusEmitter::Platform, $verdict->faults[0]->code, implode(' ', array_map(static fn (PortalFault $fault): string => $fault->motive, $verdict->faults))));
                $this->audit->inDossier($dossier, AuditAction::EInvoiceRejected, $by, \sprintf('Facture %s rejetée par la plateforme agréée (flux %s, %s)', $number, $flow, implode(', ', array_unique(array_map(static fn (PortalFault $fault): string => $fault->code, $verdict->faults)))), ['document' => $document->getId(), 'flow' => $flow]);
            }
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $failure;
        }

        return DepositOutcome::kept($einvoice, $verdict->faults);
    }

    /**
     * What the platform would say of an invoice now, nothing written: its XML, the invoice it reads, and
     * the verdict of its controls.
     *
     * @return array{xml: string, invoice: \App\Service\EInvoicing\Cii\CiiInvoice, verdict: PlatformCheck}
     */
    public function check(SalesDocument $document): array
    {
        $dossier = $document->getDossier();
        $invoice = $this->cii->of($document);
        $xml = CiiInvoiceWriter::write($invoice);
        $customer = $document->getCustomer();
        $snapshot = $this->regulatory->at($dossier->getDossierDate());
        $rates = [];
        $tree = $snapshot->value('fiscal.einvoicing.vat_rates')->getTree();
        foreach (array_keys(\is_array($tree) ? $tree : []) as $index) {
            $rates[] = (string) $snapshot->decimal('fiscal.einvoicing.vat_rates', $index);
        }
        $parties = array_map(static fn (ThirdParty $party): array => ['siren' => $party->getSiren(), 'individual' => $party->isIndividual(), 'country' => $party->getCountry()], $this->thirdParties->findByDossier($dossier));
        $sellerSiren = $invoice->seller->siren ?? '';
        $year = (int) ($invoice->issueDate ?? $document->getDate())->format('Y');

        return ['xml' => $xml, 'invoice' => $invoice, 'verdict' => PlatformControls::check(
            $customer->isIndividual(),
            $customer->getCountry(),
            $this->settings->effective($dossier)?->issuingFrom,
            $dossier->getDossierDate(),
            $this->einvoices->holds($dossier, $sellerSiren, $invoice->number, $year),
            $this->schema->errors($xml),
            CiiRules::check($invoice, $rates, $this->codes->admittedCategories()),
            PlatformDirectory::isConnected($parties, $invoice->buyer->siren),
            $invoice->buyer->siren,
            $this->lifecycle->rejectionReasons(),
            $document->isInternalCancellation(),
        )];
    }

    /** The received invoice a pièce arrived as, if the platform made it available. */
    public function ofDocument(Document $document): ?EInvoice
    {
        return $this->einvoices->findOneBy(['document' => $document]);
    }

    /**
     * Makes available the Factur-X pièces of the dossier that arrived by its date (step 6.3f): each one a
     * received EInvoice - its XML, its Factur-X (the pièce's file), the next flow's number - with 200 Déposée
     * and the platform's 201 to 203, all dated its day of arrival. Never in a template nor a snapshot; an
     * invoice the dossier already holds (same seller, number and year) never arrives - the platform would
     * reject it as a doublon. Persists and flushes (the flow's number counts the dossier's flows); answers the
     * number of invoices received.
     */
    public function receiveDue(Dossier $dossier, \DateTimeImmutable $at): int
    {
        if (!\in_array($dossier->getKind(), [DossierKind::Student, DossierKind::Group, DossierKind::AnswerKey], true)) {
            return 0;
        }

        return $this->context->within($dossier, function () use ($dossier, $at): int {
            $documents = $this->pieces->findEInvoicesToReceive($dossier);
            if ([] === $documents) {
                return 0;
            }
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->lock($dossier, LockMode::PESSIMISTIC_WRITE);
            }
            $received = 0;
            $flows = [];
            foreach ($documents as $document) {
                $xml = (string) $document->getEinvoiceXml();
                $invoice = CiiInvoiceReader::read($xml);
                $issued = $invoice->issueDate ?? $document->getReceivedOn();
                $seller = $invoice->seller->siren ?? '';
                if ($this->einvoices->holds($dossier, $seller, $invoice->number, (int) $issued->format('Y'))) {
                    continue;
                }
                $on = $document->getReceivedOn();
                $year = (int) $on->format('Y');
                $flows[$year] ??= $this->einvoices->countFlows($dossier, $year);
                $flow = \sprintf('FX-%d-%06d', $year, ++$flows[$year]);
                $einvoice = EInvoice::received($document, $invoice->number, $issued, $seller, $invoice->buyer->siren, $xml, $flow, $on, $at);
                $this->entityManager->persist($einvoice);
                foreach ([LifecycleStatus::Deposited, ...$this->lifecycle->table()->automatic] as $status) {
                    $this->entityManager->persist(new EInvoiceStatus($einvoice, $status, $on, StatusEmitter::Platform));
                }
                $this->audit->inDossier($dossier, AuditAction::EInvoiceReceived, 'Plateforme agréée', \sprintf('Facture %s de %s reçue par la plateforme agréée (flux %s)', $invoice->number, $invoice->seller->name, $flow), ['document' => $document->getId(), 'flow' => $flow]);
                $this->entityManager->flush();
                ++$received;
            }

            return $received;
        });
    }

    /**
     * Writes the customers' answers the dossier's mission programs and the dossier's date has reached (step 6.3e),
     * on the invoices deposited since the mission was given that reached their buyer: each one once, in the
     * order they fell due, dated the day they fell due (never before the invoice's latest status). An answer the
     * life cycle no longer allows is set aside, its motive in the platform's journal, and never tried again.
     * Persists; the caller flushes (DossierDates::move(), deposit()). Answers the number of statuses written.
     */
    public function deliverDueResponses(Dossier $dossier): int
    {
        $assignment = $this->missions->assignmentOf($dossier);
        $responses = $assignment?->getMission()->getCustomerResponses() ?? [];
        if (null === $assignment || [] === $responses) {
            return 0;
        }

        return $this->context->within($dossier, function () use ($dossier, $responses, $assignment): int {
            $on = $dossier->getDossierDate();
            $einvoices = [];
            $posted = [];
            $rows = [];
            foreach ($this->einvoices->findInvoicesDepositedSince($dossier, $assignment->getGivenAt()) as $einvoice) {
                $statuses = $this->statuses->findOfInvoice($einvoice);
                $document = $einvoice->getSalesDocument();
                if (null === $document || [] === $statuses || LifecycleStatus::Deposited !== $statuses[0]->getCode()) {
                    continue;
                }
                $id = (int) $einvoice->getId();
                $einvoices[$id] = $einvoice;
                $posted[$id] = $statuses;
                $rows[] = ['id' => $id, 'customer' => $document->getCustomer()->getCode(), 'depositedOn' => $einvoice->getDepositedOn()];
            }
            $written = 0;
            $reasons = $this->lifecycle->refusalReasons();
            foreach (CustomerResponseSchedule::due($responses, $rows, $this->deliveries->handledKeys($dossier), $on) as $due) {
                $einvoice = $einvoices[$due->invoice];
                $response = $due->response;
                $refusal = LifecycleRules::refusal($this->lifecycle->table(), array_map(static fn (EInvoiceStatus $status): LifecycleStatus => $status->getCode(), $posted[$due->invoice]), $response->status);
                if (null !== $refusal) {
                    $this->entityManager->persist(EInvoiceResponseDelivery::skipped($einvoice, $response->key, $due->dueOn, $on, $refusal->motive));
                    continue;
                }
                $latest = $posted[$due->invoice][\count($posted[$due->invoice]) - 1]->getPostedOn();
                $reasonText = null === $response->reason ? $response->comment : trim(($reasons[$response->reason] ?? $response->reason).(null === $response->comment ? '' : ' : '.$response->comment));
                $status = new EInvoiceStatus($einvoice, $response->status, max($due->dueOn, $latest), StatusEmitter::Buyer, $response->reason, $reasonText);
                $this->entityManager->persist($status);
                $this->entityManager->persist(EInvoiceResponseDelivery::written($status, $response->key, $due->dueOn, $on));
                $posted[$due->invoice][] = $status;
                $customer = $einvoice->getSalesDocument()?->getCustomer()->getName() ?? '';
                $this->audit->inDossier($dossier, AuditAction::EInvoiceStatusPosted, 'Plateforme agréée', \sprintf('Facture %s : statut %d %s reçu de %s', $einvoice->getNumber(), $response->status->value, $response->status->label(), $customer), ['flow' => $einvoice->getFlowNumber(), 'status' => $response->status->value]);
                ++$written;
            }

            return $written;
        });
    }

    /** 209 Complétée (step 6.3e): the supplier answers a 208 Suspendue with the documents asked for, a comment saying which. */
    public function complete(EInvoice $einvoice, string $comment, User $by): ?PortalFault
    {
        if ('' === trim($comment)) {
            return self::nonConforming('Un statut « Complétée » dit en commentaire quelles pièces sont jointes.');
        }

        return $this->post($einvoice, LifecycleStatus::Completed, StatusEmitter::Supplier, $by, trim($comment), static fn (): ?PortalFault => null);
    }

    /**
     * 212 Encaissée (step 6.3e): a payment received on an invoice whose VAT is due on receipt, its day and its
     * amounts by VAT rate (PaymentByRate proposes them) - REJ_RG on an invoice whose VAT is due on the debit,
     * REJ_ENCAISSEMENT past the invoice's total at a rate.
     *
     * @param array<array-key, Money> $collected VAT rate (« 20 », « 5.5 ») => amount collected
     */
    public function collect(EInvoice $einvoice, \DateTimeImmutable $paidOn, array $collected, User $by): ?PortalFault
    {
        $document = $einvoice->getSalesDocument() ?? throw new \LogicException('A collection is declared on an invoice the dossier issued.');
        if ($paidOn > $einvoice->getDossier()->getDossierDate()) {
            return self::nonConforming(\sprintf('L’encaissement du %s est postérieur à la date du dossier.', FrenchFormat::date($paidOn)));
        }
        $collected = array_filter($collected, static fn (Money $amount): bool => !$amount->isZero());
        $cents = [];
        foreach ($collected as $rate => $amount) {
            $cents[(string) $rate] = $amount->cents;
        }

        return $this->post($einvoice, LifecycleStatus::Collected, StatusEmitter::Supplier, $by, null, fn (array $statuses): ?PortalFault => LifecycleRules::onReceiptsRefusal($document->isVatOnReceipts())
            ?? LifecycleRules::collectionRefusal($collected, self::collectedByRate($statuses), $this->totalsByRate($einvoice)), $cents, $paidOn);
    }

    /**
     * A buyer's status the teacher sets by hand in a student's dossier (step 6.3e), signed with their name: 204 to
     * 208, 210 with its motive (`refusal_reasons`), 211.
     */
    public function respondAsBuyer(EInvoice $einvoice, LifecycleStatus $status, ?string $reason, ?string $comment, User $teacher): ?PortalFault
    {
        if (StatusEmitter::Buyer !== $status->emitter()) {
            throw new \LogicException('A teacher sets a buyer’s status.');
        }
        $reasons = $this->lifecycle->refusalReasons();
        $comment = null === $comment || '' === trim($comment) ? null : trim($comment);
        $reason = LifecycleStatus::Refused === $status ? $reason : null;
        if (LifecycleStatus::Refused === $status && !isset($reasons[$reason ?? ''])) {
            return self::nonConforming('Un refus porte son motif, choisi dans la liste de la plateforme.');
        }
        $text = null === $reason ? $comment : $reasons[$reason].(null === $comment ? '' : ' : '.$comment);

        return $this->post($einvoice, $status, StatusEmitter::Teacher, $teacher, $text, static fn (): ?PortalFault => null, reason: $reason);
    }

    /** The internal credit note cancelling a refused or rejected invoice, draft or validated; null for none. */
    public function cancellationOf(SalesDocument $invoice): ?SalesDocument
    {
        return $this->salesDocuments->findCancellationOf($invoice);
    }

    /**
     * Whether an invoice is to be cancelled by an internal credit note (step 6.3e): an invoice (not a deposit
     * invoice, nor a credit note) its customer refused or the platform rejected, with no cancellation yet.
     */
    public function awaitsCancellation(EInvoice $einvoice): bool
    {
        $document = $einvoice->getSalesDocument();

        return null !== $document && SalesDocumentType::Invoice === $document->getType() && self::isClosed($this->statusesOf($einvoice)) && null === $this->cancellationOf($document);
    }

    /**
     * « Établir l'avoir d'annulation » (step 6.3e): the total credit note of an invoice refused or rejected, marked
     * internal (SalesDocuments::cancel()), under a lock on the dossier's row; the sentence that refuses, else the
     * draft. Flushes.
     */
    public function cancel(EInvoice $einvoice, User $by): SalesDocument|string
    {
        $document = $einvoice->getSalesDocument() ?? throw new \LogicException('Only an issued invoice is cancelled.');
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($document->getDossier(), LockMode::PESSIMISTIC_WRITE);
            $existing = $this->cancellationOf($document);
            if (null !== $existing || !$this->awaitsCancellation($einvoice)) {
                $connection->rollBack();

                return null !== $existing
                    ? \sprintf('La facture %s a déjà son avoir d’annulation.', $einvoice->getNumber())
                    : \sprintf('La facture %s n’est ni refusée ni rejetée : elle ne s’annule pas par un avoir interne.', $einvoice->getNumber());
            }
            $credit = $this->documents->cancel($document, $by);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $failure;
        }

        return $credit;
    }

    /**
     * The invoice's total including tax by VAT rate, as the XML deposited says it (« 20 », « 5.5 » => amount).
     *
     * @return array<string, Money>
     */
    public function totalsByRate(EInvoice $einvoice): array
    {
        $totals = [];
        foreach (CiiInvoiceReader::read($einvoice->getXml())->vatBreakdown as $line) {
            if (null === $line->rate) {
                continue;
            }
            $rate = self::rateKey($line->rate);
            $totals[$rate] = ($totals[$rate] ?? Money::zero())->plus($line->base)->plus($line->vat);
        }

        return $totals;
    }

    /**
     * What the 212 statuses posted so far collected, by rate.
     *
     * @param list<EInvoiceStatus> $statuses
     *
     * @return array<string, Money>
     */
    public static function collectedByRate(array $statuses): array
    {
        $sums = [];
        foreach ($statuses as $status) {
            foreach ($status->getCollected() ?? [] as $rate => $cents) {
                $sums[(string) $rate] = ($sums[(string) $rate] ?? Money::zero())->plus(Money::cents($cents));
            }
        }

        return $sums;
    }

    /**
     * Refused or rejected: its latest status other than 212 is 210 or 213.
     *
     * @param list<EInvoiceStatus> $statuses
     */
    public static function isClosed(array $statuses): bool
    {
        foreach (array_reverse($statuses) as $status) {
            if (LifecycleStatus::Collected !== $status->getCode()) {
                return \in_array($status->getCode(), [LifecycleStatus::Refused, LifecycleStatus::Rejected], true);
            }
        }

        return false;
    }

    /** A VAT rate as the statuses key it: « 20 », « 5.5 ». */
    public static function rateKey(BigDecimal $rate): string
    {
        return (string) $rate->strippedOfTrailingZeros();
    }

    /**
     * Posts a status on an invoice under a lock on its row, once LifecycleRules and the gesture's own check accept it.
     *
     * @param callable(list<EInvoiceStatus>): ?PortalFault $check
     * @param array<string, int>|null                         $collected
     */
    private function post(EInvoice $einvoice, LifecycleStatus $code, StatusEmitter $emitter, User $by, ?string $text, callable $check, ?array $collected = null, ?\DateTimeImmutable $paidOn = null, ?string $reason = null): ?PortalFault
    {
        $dossier = $einvoice->getDossier();
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($einvoice, LockMode::PESSIMISTIC_WRITE);
            $statuses = $this->statusesOf($einvoice);
            $fault = LifecycleRules::refusal($this->lifecycle->table(), array_map(static fn (EInvoiceStatus $status): LifecycleStatus => $status->getCode(), $statuses), $code) ?? $check($statuses);
            if (null !== $fault) {
                $connection->rollBack();

                return $fault;
            }
            $this->entityManager->persist(new EInvoiceStatus($einvoice, $code, $dossier->getDossierDate(), $emitter, $reason, $text, $collected, $by, $paidOn));
            $this->audit->inDossier($dossier, AuditAction::EInvoiceStatusPosted, $by, \sprintf('Facture %s : statut %d %s envoyé à la plateforme', $einvoice->getNumber(), $code->value, $code->label()), ['flow' => $einvoice->getFlowNumber(), 'status' => $code->value]);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $failure) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $failure;
        }

        return null;
    }

    private static function nonConforming(string $motive): PortalFault
    {
        return new PortalFault('REJ_INEX', $motive, 'La plateforme contrôle qu’un statut porte les données qu’il doit transmettre : un commentaire, un motif, une date et des montants.');
    }

    private static function alreadyDeposited(EInvoice $einvoice): string
    {
        return \sprintf('La facture %s est déjà sur la plateforme (flux %s) : une facture ne se dépose qu’une fois.', $einvoice->getNumber(), $einvoice->getFlowNumber());
    }
}
