<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Identity\User;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Audit\AuditAction;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\EInvoicing\StatusEmitter;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\AuditTrail;
use App\Service\EInvoicing\Cii\CiiCodes;
use App\Service\EInvoicing\Cii\CiiInvoiceFromSales;
use App\Service\EInvoicing\Cii\CiiInvoiceWriter;
use App\Service\EInvoicing\Cii\CiiRules;
use App\Service\EInvoicing\Cii\CiiSchema;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Sales\SalesDocuments;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Shared\Storage\DossierFiles;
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

    public function deposit(SalesDocument $document, User|string $by): DepositOutcome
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
            $einvoice = EInvoice::issued($document, $number, $invoice->issueDate ?? $document->getDate(), $invoice->seller->siren ?? '', $invoice->buyer->siren, $xml, $key, $flow, $on, $actor);
            $this->entityManager->persist($einvoice);
            if ([] === $verdict->faults) {
                foreach ([LifecycleStatus::Deposited, ...$this->lifecycle->table()->automatic] as $status) {
                    $this->entityManager->persist(new EInvoiceStatus($einvoice, $status, $on, StatusEmitter::Platform));
                }
                $this->audit->inDossier($dossier, AuditAction::EInvoiceDeposited, $by, \sprintf('Facture %s déposée sur la plateforme agréée (flux %s)', $number, $flow), ['document' => $document->getId(), 'flow' => $flow]);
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
        )];
    }

    private static function alreadyDeposited(EInvoice $einvoice): string
    {
        return \sprintf('La facture %s est déjà sur la plateforme (flux %s) : une facture ne se dépose qu’une fois.', $einvoice->getNumber(), $einvoice->getFlowNumber());
    }
}
