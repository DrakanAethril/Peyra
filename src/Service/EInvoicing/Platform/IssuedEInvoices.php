<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Entity\Banking\PaymentAllocation;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Banking\PaymentRepository;
use App\Repository\EInvoicing\EInvoiceRepository;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Service\EInvoicing\Cii\CiiInvoiceReader;
use App\Service\Shared\Money;

/**
 * The readings of the invoices a dossier issued on the simulated platform (lot 6, step 6.3e), for Pièces ›
 * Factures électroniques › Émises and the platform's page: each invoice with its latest status, whether it
 * awaits its internal cancellation credit note (refused or rejected, not cancelled), and the payments still
 * to declare on an invoice whose VAT is due on receipt - what was allocated to it (PaymentAllocation, a
 * dishonoured payment left out) less what its 212 Encaissée declared. The list reads the dossier in a fixed
 * number of queries.
 */
final readonly class IssuedEInvoices
{
    public function __construct(
        private EInvoiceRepository $einvoices,
        private EInvoiceStatusRepository $statuses,
        private SalesDocumentRepository $documents,
        private PaymentRepository $payments,
        private EInvoicePlatform $platform,
    ) {
    }

    /** @return list<IssuedEInvoiceRow> newest deposit first */
    public function rows(Dossier $dossier): array
    {
        $einvoices = $this->einvoices->findIssuedOf($dossier);
        $byInvoice = [];
        foreach ($this->statuses->findOfDossier($dossier) as $status) {
            $byInvoice[(int) $status->getEinvoice()->getId()][] = $status;
        }
        $cancelled = array_flip($this->documents->findCancelledInvoiceIds($dossier));
        $entryIds = [];
        foreach ($einvoices as $einvoice) {
            $document = $einvoice->getSalesDocument();
            $entry = $document?->getEntry()?->getId();
            if (null !== $document && null !== $entry && $document->isVatOnReceipts()) {
                $entryIds[] = $entry;
            }
        }
        $allocated = self::allocatedByEntry($this->payments->allocationsOf($entryIds));
        $rows = [];
        foreach ($einvoices as $einvoice) {
            $document = $einvoice->getSalesDocument();
            $statuses = $byInvoice[(int) $einvoice->getId()] ?? [];
            $closed = EInvoicePlatform::isClosed($statuses);
            $entry = $document?->getEntry()?->getId();
            $toDeclare = null === $entry || $closed ? null : self::left($allocated[$entry] ?? Money::zero(), $statuses);
            $rows[] = new IssuedEInvoiceRow(
                $einvoice,
                $document?->getCustomer()->getName() ?? '',
                CiiInvoiceReader::read($einvoice->getXml())->totals->grandTotal ?? Money::zero(),
                [] === $statuses ? null : $statuses[\count($statuses) - 1],
                $closed && SalesDocumentType::Invoice === $document?->getType() && !isset($cancelled[(int) $document->getId()]),
                $toDeclare,
            );
        }

        return array_reverse($rows);
    }

    /**
     * What is left to declare by 212 Encaissée on an invoice whose VAT is due on receipt; null when nothing is
     * (another invoice, refused or rejected, every payment declared).
     */
    public function toDeclare(EInvoice $einvoice): ?Money
    {
        $document = $einvoice->getSalesDocument();
        $entry = $document?->getEntry()?->getId();
        if (null === $document || null === $entry || !$document->isVatOnReceipts()) {
            return null;
        }
        $statuses = $this->platform->statusesOf($einvoice);
        if (EInvoicePlatform::isClosed($statuses)) {
            return null;
        }

        return self::left(self::allocatedByEntry($this->payments->allocationsOf([$entry]))[$entry] ?? Money::zero(), $statuses);
    }

    /**
     * The status 212 proposed at levels G and B (Assistance::proposesPaymentStatus()): what is left to declare, the
     * day of the latest payment allocated, the amounts by rate (PaymentByRate); null when nothing is left.
     */
    public function proposedCollection(EInvoice $einvoice): ?CollectionProposal
    {
        $left = $this->toDeclare($einvoice);
        $entry = $einvoice->getSalesDocument()?->getEntry()?->getId();
        if (null === $left || null === $entry) {
            return null;
        }
        $paidOn = null;
        foreach ($this->payments->allocationsOf([$entry]) as $allocation) {
            $payment = $allocation->getPayment();
            if (null === $payment->getDishonouredOn() && (null === $paidOn || $payment->getPaidOn() > $paidOn)) {
                $paidOn = $payment->getPaidOn();
            }
        }

        return new CollectionProposal($paidOn ?? $einvoice->getDossier()->getDossierDate(), $left, PaymentByRate::split($left, $this->platform->totalsByRate($einvoice), EInvoicePlatform::collectedByRate($this->platform->statusesOf($einvoice))));
    }

    /**
     * @param list<PaymentAllocation> $allocations
     *
     * @return array<int, Money> entry id => amount allocated by payments that were not dishonoured
     */
    private static function allocatedByEntry(array $allocations): array
    {
        $sums = [];
        foreach ($allocations as $allocation) {
            if (null !== $allocation->getPayment()->getDishonouredOn()) {
                continue;
            }
            $entry = (int) $allocation->getInvoice()->getId();
            $sums[$entry] = ($sums[$entry] ?? Money::zero())->plus($allocation->getAmount());
        }

        return $sums;
    }

    /** @param list<EInvoiceStatus> $statuses */
    private static function left(Money $allocated, array $statuses): ?Money
    {
        $declared = Money::sum(EInvoicePlatform::collectedByRate(array_values(array_filter($statuses, static fn (EInvoiceStatus $status): bool => LifecycleStatus::Collected === $status->getCode()))));
        $left = $allocated->minus($declared);

        return $left->isPositive() ? $left : null;
    }
}
