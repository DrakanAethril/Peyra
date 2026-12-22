<?php

declare(strict_types=1);

namespace App\Service\Mission\Play;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\EInvoicing\EReportingFiling;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\EInvoiceDirection;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingPeriodState;
use App\Enum\EInvoicing\EReportingStatus;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\Sales\SalesDocumentState;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Banking\PaymentRepository;
use App\Service\EInvoicing\EInvoicingSettingsSheet;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The e-invoicing tasks a mission's dossier ticks (lot 6, step 6.3j1), for one dossier or a class's at once
 * (MissionDetections, inside a context across them): the facts read in a fixed number of grouped queries - the
 * invoicing documents and the invoices on the platform with their statuses, the cancellations, the payments
 * allocated, the e-reporting filings -, decided by the pure EInvoicingTaskRules. The e-reporting task alone reads the
 * calendar of each dossier that filed one, a fixed number of queries for each (step 9B.10b).
 */
final readonly class EInvoicingDetections
{
    public const array CHECKS = [MissionTaskCheck::EInvoiceDeposited, MissionTaskCheck::EInvoiceCancelled, MissionTaskCheck::EInvoiceCollected, MissionTaskCheck::EInvoiceAnswered, MissionTaskCheck::EReportingFiled];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PaymentRepository $payments,
        private EInvoicingSettingsSheet $settings,
        private EReportingFilings $eReporting,
    ) {
    }

    /**
     * @param array<int, Dossier>    $dossiers by id
     * @param list<MissionTaskCheck> $checks   among CHECKS
     *
     * @return array<int, array<string, bool>> by dossier id, then by MissionTaskCheck value
     */
    public function of(array $dossiers, array $checks): array
    {
        $ids = array_keys($dossiers);
        $wants = static fn (MissionTaskCheck $check): bool => \in_array($check, $checks, true);
        $platform = $wants(MissionTaskCheck::EInvoiceDeposited) || $wants(MissionTaskCheck::EInvoiceCancelled) || $wants(MissionTaskCheck::EInvoiceCollected) || $wants(MissionTaskCheck::EInvoiceAnswered);
        [$einvoices, $statuses] = $platform ? $this->platform($ids) : [[], []];
        $deposited = $wants(MissionTaskCheck::EInvoiceDeposited) ? $this->documents($ids, $einvoices) : [];
        $issuing = $wants(MissionTaskCheck::EInvoiceDeposited) ? $this->issuingFrom($dossiers) : [];
        $cancelled = $wants(MissionTaskCheck::EInvoiceCancelled) ? $this->cancelledIds($ids) : [];
        $allocated = $wants(MissionTaskCheck::EInvoiceCollected) ? $this->allocated($einvoices) : [];
        $filings = $wants(MissionTaskCheck::EReportingFiled) ? $this->filings($ids) : [];

        $issued = [];
        $received = [];
        foreach ($einvoices as $einvoice) {
            $id = (int) $einvoice->getId();
            $dossier = (int) $einvoice->getDossier()->getId();
            $own = $statuses[$id] ?? [];
            if (EInvoiceDirection::Received === $einvoice->getDirection()) {
                $received[$dossier][] = array_map(static fn (EInvoiceStatus $status): int => $status->getCode()->value, $own);
                continue;
            }
            $document = $einvoice->getSalesDocument();
            $entry = $document?->getEntry()?->getId();
            $issued[$dossier][] = [
                'closed' => EInvoicePlatform::isClosed($own) && SalesDocumentType::Invoice === $document?->getType(),
                'cancelled' => isset($cancelled[(int) $document?->getId()]),
                'onReceipts' => true === $document?->isVatOnReceipts(),
                'allocated' => null === $entry ? 0 : ($allocated[$entry] ?? 0),
                'declared' => Money::sum(EInvoicePlatform::collectedByRate($own))->cents,
            ];
        }

        $detected = [];
        foreach ($ids as $id) {
            foreach ($checks as $check) {
                $detected[$id][$check->value] = match ($check) {
                    MissionTaskCheck::EInvoiceDeposited => EInvoicingTaskRules::deposited($deposited[$id] ?? [], $issuing[$id] ?? null),
                    MissionTaskCheck::EInvoiceCancelled => EInvoicingTaskRules::cancelled($issued[$id] ?? []),
                    MissionTaskCheck::EInvoiceCollected => EInvoicingTaskRules::collected($issued[$id] ?? []),
                    MissionTaskCheck::EInvoiceAnswered => EInvoicingTaskRules::answered($received[$id] ?? []),
                    MissionTaskCheck::EReportingFiled => EInvoicingTaskRules::filed($filings[$id] ?? [], isset($filings[$id]) && $this->awaitsAFiling($dossiers[$id])),
                    default => false,
                };
            }
        }

        return $detected;
    }

    /**
     * The invoices on the platform, their sales documents loaded, and their statuses in the order posted.
     *
     * @param list<int> $ids
     *
     * @return array{list<EInvoice>, array<int, list<EInvoiceStatus>>}
     */
    private function platform(array $ids): array
    {
        /** @var list<EInvoice> $einvoices */
        $einvoices = $this->entityManager->createQueryBuilder()
            ->select('e', 's')->from(EInvoice::class, 'e')
            ->leftJoin('e.salesDocument', 's')
            ->andWhere('e.dossier IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('e.id', 'ASC')
            ->getQuery()->getResult();
        /** @var list<EInvoiceStatus> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('t')->from(EInvoiceStatus::class, 't')
            ->andWhere('t.dossier IN (:ids)')->setParameter('ids', $ids)
            ->orderBy('t.id', 'ASC')
            ->getQuery()->getResult();
        $statuses = [];
        foreach ($rows as $status) {
            $statuses[(int) $status->getEinvoice()->getId()][] = $status;
        }

        return [$einvoices, $statuses];
    }

    /**
     * The invoicing documents validated, with their customer's place and whether they were deposited.
     *
     * @param list<int>      $ids
     * @param list<EInvoice> $einvoices
     *
     * @return array<int, list<array{date: string, individual: bool, country: string, deposited: bool}>>
     */
    private function documents(array $ids, array $einvoices): array
    {
        $deposited = [];
        foreach ($einvoices as $einvoice) {
            $document = $einvoice->getSalesDocument();
            if (null !== $document) {
                $deposited[(int) $document->getId()] = true;
            }
        }
        /** @var list<array{id: int|string, dossier: int|string, date: \DateTimeImmutable, individual: bool|int|string, country: string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('s.id', 'IDENTITY(s.dossier) AS dossier', 's.date', 'c.individual', 'c.country')
            ->from(SalesDocument::class, 's')
            ->join('s.customer', 'c')
            ->andWhere('s.dossier IN (:ids)')->setParameter('ids', $ids)
            ->andWhere('s.state = :validated')->setParameter('validated', SalesDocumentState::Validated)
            ->andWhere('s.type IN (:types)')->setParameter('types', [SalesDocumentType::Invoice, SalesDocumentType::CreditNote, SalesDocumentType::Deposit])
            ->andWhere('s.internalCancellation = false')
            ->getQuery()->getArrayResult();
        $documents = [];
        foreach ($rows as $row) {
            $documents[(int) $row['dossier']][] = ['date' => $row['date']->format('Y-m-d'), 'individual' => (bool) $row['individual'], 'country' => $row['country'], 'deposited' => isset($deposited[(int) $row['id']])];
        }

        return $documents;
    }

    /**
     * The day each dossier enters the issuing (its settings, else the legal day of its size at its date).
     *
     * @param array<int, Dossier> $dossiers
     *
     * @return array<int, ?string> Y-m-d
     */
    private function issuingFrom(array $dossiers): array
    {
        /** @var list<EInvoicingSettings> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('x')->from(EInvoicingSettings::class, 'x')
            ->andWhere('x.dossier IN (:ids)')->setParameter('ids', array_keys($dossiers))
            ->getQuery()->getResult();
        $own = [];
        foreach ($rows as $settings) {
            $own[(int) $settings->getDossier()->getId()] = $settings;
        }
        $legal = [];
        $issuing = [];
        foreach ($dossiers as $id => $dossier) {
            $settings = $own[$id] ?? new EInvoicingSettings($dossier);
            if (null !== $settings->getIssuingFrom()) {
                $issuing[$id] = $settings->getIssuingFrom()->format('Y-m-d');
                continue;
            }
            $key = $dossier->getDossierDate()->format('Y-m-d').'|'.$settings->getCompanySize()->value;
            if (!\array_key_exists($key, $legal)) {
                $legal[$key] = $this->settings->calendar($dossier, $settings->getCompanySize())?->issuingFrom->format('Y-m-d');
            }
            $issuing[$id] = $legal[$key];
        }

        return $issuing;
    }

    /**
     * The invoices an internal credit note cancels (validated).
     *
     * @param list<int> $ids
     *
     * @return array<int, true> sales document id
     */
    private function cancelledIds(array $ids): array
    {
        /** @var list<array{source: int|string|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(s.source) AS source')->from(SalesDocument::class, 's')
            ->andWhere('s.dossier IN (:ids)')->setParameter('ids', $ids)
            ->andWhere('s.internalCancellation = true')
            ->andWhere('s.state = :validated')->setParameter('validated', SalesDocumentState::Validated)
            ->getQuery()->getArrayResult();
        $cancelled = [];
        foreach ($rows as $row) {
            if (null !== $row['source']) {
                $cancelled[(int) $row['source']] = true;
            }
        }

        return $cancelled;
    }

    /**
     * What payments not dishonoured allocated to each issued invoice's entry whose VAT is due on receipt.
     *
     * @param list<EInvoice> $einvoices
     *
     * @return array<int, int> entry id => cents
     */
    private function allocated(array $einvoices): array
    {
        $entries = [];
        foreach ($einvoices as $einvoice) {
            $document = $einvoice->getSalesDocument();
            $entry = $document?->getEntry()?->getId();
            if (null !== $document && null !== $entry && $document->isVatOnReceipts()) {
                $entries[] = $entry;
            }
        }
        $sums = [];
        foreach ($this->payments->allocationsOf($entries) as $allocation) {
            if (null === $allocation->getPayment()->getDishonouredOn()) {
                $entry = (int) $allocation->getInvoice()->getId();
                $sums[$entry] = ($sums[$entry] ?? 0) + $allocation->getAmount()->cents;
            }
        }

        return $sums;
    }

    /** A period of the dossier's e-reporting, transactions or payments, is over with operations and not transmitted. */
    private function awaitsAFiling(Dossier $dossier): bool
    {
        foreach (EReportingKind::cases() as $kind) {
            foreach ($this->eReporting->calendar($dossier, $kind) as $row) {
                if (\in_array($row['state'], [EReportingPeriodState::ToFile, EReportingPeriodState::Late], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, list<array{period: string, accepted: bool}>>
     */
    private function filings(array $ids): array
    {
        /** @var list<EReportingFiling> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('f')->from(EReportingFiling::class, 'f')
            ->andWhere('f.dossier IN (:ids)')->setParameter('ids', $ids)
            ->getQuery()->getResult();
        $filings = [];
        foreach ($rows as $filing) {
            $filings[(int) $filing->getDossier()->getId()][] = ['period' => $filing->getKind()->value.'|'.$filing->getPeriodStart()->format('Y-m-d'), 'accepted' => EReportingStatus::Deposited === $filing->getStatus()];
        }

        return $filings;
    }
}
