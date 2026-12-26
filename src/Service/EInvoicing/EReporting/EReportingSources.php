<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\Sales\SalesDocument;
use App\Entity\Sales\TillReport;
use App\Enum\Document\DocumentState;
use App\Enum\Document\DocumentType;
use App\Enum\Sales\SalesDocumentState;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Banking\PaymentRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Repository\Sales\TillReportRepository;
use App\Service\Document\VatLine;
use App\Service\EInvoicing\OperationCategories;
use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Sales\SalesDeposit;
use App\Service\Sales\SalesLine;
use App\Service\Shared\Money;
use App\Service\Tax\Vat\VatBooks;
use App\Service\Tax\Vat\VatEntryReading;
use App\Service\Tax\Vat\VatItem;
use App\Service\Tax\Vat\VatLineFact;
use App\Service\Tax\Vat\VatOperation;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * What the e-reporting of a period reads (lot 6, step 6.3h), in a fixed number of queries:
 *
 * - the validated invoices, credit notes and deposit invoices of a sale dated in the period - never a credit
 *   note of internal cancellation, which voids a document nobody received -, their customer with them, each
 *   line's letter from its article's revenue account; a final invoice's bases net of the deposits it deducts,
 *   which were reported when issued;
 * - the days of the till dated in the period (« tickets Z », TillReport, step 9D.B): sales to customers who are not
 *   named, each category and rate its own;
 * - the posted purchase invoices (pièces) of a supplier established outside France dated in the period: their
 *   bases and VAT by rate from the VAT reading of their entry (an acquisition, LB; a service of a supplier not
 *   established, PS), else from the pièce; the category the reading proposes, else the charge accounts' (goods
 *   for 601, 602, 605 to 607, a fixed asset; services otherwise);
 * - for the payments (step 6.3i), the validated invoices and deposit invoices whose VAT is due on receipt, their
 *   customer, whether they were deposited on the platform, their total including tax
 *   by rate net of the deposits deducted, and the payments allocated to their entry (PaymentAllocation, a
 *   dishonoured payment left out) - every one, whatever its day: the earlier ones count for the split by rate.
 */
final readonly class EReportingSources
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ArticleRepository $articles,
        private PaymentRepository $payments,
        private TillReportRepository $tillReports,
    ) {
    }

    /**
     * The days on which each dossier has something its transactions transmit - a sale to a private customer or outside
     * France, a day of the till, a foreign purchase -, between its two days: sales() and purchases() read for the
     * calendars alone, in three queries whatever the dossiers.
     *
     * @param array<int, array{\DateTimeImmutable, \DateTimeImmutable}> $spans a dossier's id => its first and last days
     *
     * @return array<int, list<\DateTimeImmutable>>
     */
    public function transactionDays(array $spans): array
    {
        if ([] === $spans) {
            return [];
        }
        $from = min(array_column($spans, 0))->format('Y-m-d');
        $to = max(array_column($spans, 1))->format('Y-m-d');
        $read = static function (QueryBuilder $query, string $alias) use ($spans, $from, $to): array {
            /** @var list<array{dossier: int|string, day: \DateTimeImmutable, individual?: bool, country?: string}> $rows */
            $rows = $query->distinct()
                ->addSelect('IDENTITY('.$alias.'.dossier) AS dossier')
                ->andWhere($alias.'.dossier IN (:dossiers)')
                ->setParameter('dossiers', array_keys($spans))
                ->setParameter('from', $from)
                ->setParameter('to', $to)
                ->getQuery()
                ->getResult();

            return $rows;
        };
        $sales = $read($this->entityManager->createQueryBuilder()
            ->select('d.date AS day', 'c.individual', 'c.country')
            ->from(SalesDocument::class, 'd')
            ->join('d.customer', 'c')
            ->where('d.state = :validated')
            ->andWhere('d.type IN (:types)')
            ->andWhere('d.internalCancellation = false')
            ->andWhere('d.date BETWEEN :from AND :to')
            ->setParameter('validated', SalesDocumentState::Validated)
            ->setParameter('types', [SalesDocumentType::Invoice, SalesDocumentType::CreditNote, SalesDocumentType::Deposit]), 'd');
        $rows = [
            ...array_filter($sales, static fn (array $sale): bool => ($sale['individual'] ?? false) || !\in_array($sale['country'] ?? '', EReportingSale::DOMESTIC, true)),
            ...$read($this->entityManager->createQueryBuilder()
                ->select('r.day AS day')
                ->from(TillReport::class, 'r')
                ->where('r.day BETWEEN :from AND :to'), 'r'),
            ...$read($this->foreignPurchases()->select('p.documentDate AS day'), 'p'),
        ];
        $days = [];
        foreach ($rows as ['dossier' => $dossier, 'day' => $day]) {
            [$first, $last] = $spans[(int) $dossier];
            if ($day >= $first && $day <= $last) {
                $days[(int) $dossier][] = $day;
            }
        }

        return $days;
    }

    /**
     * The invoices whose VAT is due on receipt issued by `$to`, with their payments.
     *
     * @return list<EReportingPaidInvoice>
     */
    public function paidInvoices(Dossier $dossier, \DateTimeImmutable $to): array
    {
        return $this->paidInvoicesOf([(int) $dossier->getId() => $to])[(int) $dossier->getId()] ?? [];
    }

    /**
     * The same of several dossiers, each up to its day, in three queries.
     *
     * @param array<int, \DateTimeImmutable> $until a dossier's id => the last day read
     *
     * @return array<int, list<EReportingPaidInvoice>>
     */
    public function paidInvoicesOf(array $until): array
    {
        if ([] === $until) {
            return [];
        }
        /** @var list<SalesDocument> $documents */
        $documents = $this->entityManager->createQueryBuilder()
            ->select('d', 'c')
            ->from(SalesDocument::class, 'd')
            ->join('d.customer', 'c')
            ->where('d.dossier IN (:dossiers)')
            ->andWhere('d.state = :validated')
            ->andWhere('d.type IN (:types)')
            ->andWhere('d.vatOnReceipts = true')
            ->andWhere('d.internalCancellation = false')
            ->andWhere('d.date <= :to')
            ->setParameter('dossiers', array_keys($until))
            ->setParameter('validated', SalesDocumentState::Validated)
            ->setParameter('types', [SalesDocumentType::Invoice, SalesDocumentType::Deposit])
            ->setParameter('to', max($until)->format('Y-m-d'))
            ->orderBy('d.date')
            ->addOrderBy('d.number')
            ->getQuery()
            ->getResult();
        $documents = array_values(array_filter($documents, static fn (SalesDocument $document): bool => $document->getDate() <= $until[(int) $document->getDossier()->getId()]));
        if ([] === $documents) {
            return [];
        }
        /** @var list<int> $deposited */
        $deposited = array_map('intval', $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.salesDocument)')
            ->from(EInvoice::class, 'e')
            ->where('e.dossier IN (:dossiers)')
            ->andWhere('e.salesDocument IN (:documents)')
            ->setParameter('dossiers', array_keys($until))
            ->setParameter('documents', $documents)
            ->getQuery()
            ->getSingleColumnResult());
        $entryIds = array_values(array_filter(array_map(static fn (SalesDocument $document): ?int => $document->getEntry()?->getId(), $documents)));
        $paid = [];
        foreach ($this->payments->allocationsOf($entryIds) as $allocation) {
            $payment = $allocation->getPayment();
            if (null === $payment->getDishonouredOn()) {
                $paid[(int) $allocation->getInvoice()->getId()][] = ['paidOn' => $payment->getPaidOn(), 'amount' => $allocation->getAmount()];
            }
        }

        $invoices = [];
        foreach ($documents as $document) {
            $customer = $document->getCustomer();
            $totals = [];
            foreach (self::netOfDeposits($document->getTotals()->vatLines, $document->getDeposits() ?? []) as $line) {
                $rate = EReportingTransactions::rateKey($line->rate);
                $totals[$rate] = ($totals[$rate] ?? Money::zero())->plus($line->base)->plus($line->vat);
            }
            $invoices[(int) $document->getDossier()->getId()][] = new EReportingPaidInvoice(
                $document->getId(),
                (string) $document->getNumber(),
                $document->getDate(),
                $customer->getName(),
                $customer->isIndividual(),
                $customer->getCountry(),
                $customer->getVatNumber(),
                \in_array((int) $document->getId(), $deposited, true),
                $totals,
                $paid[(int) $document->getEntry()?->getId()] ?? [],
            );
        }

        return $invoices;
    }

    /** @return list<EReportingSale> */
    public function sales(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<SalesDocument> $documents */
        $documents = $this->entityManager->createQueryBuilder()
            ->select('d', 'c')
            ->from(SalesDocument::class, 'd')
            ->join('d.customer', 'c')
            ->where('d.dossier = :dossier')
            ->andWhere('d.state = :validated')
            ->andWhere('d.type IN (:types)')
            ->andWhere('d.internalCancellation = false')
            ->andWhere('d.date BETWEEN :from AND :to')
            ->setParameter('dossier', $dossier)
            ->setParameter('validated', SalesDocumentState::Validated)
            ->setParameter('types', [SalesDocumentType::Invoice, SalesDocumentType::CreditNote, SalesDocumentType::Deposit])
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('d.date')
            ->addOrderBy('d.number')
            ->getQuery()
            ->getResult();
        $sales = array_map(self::tillSale(...), $this->tillReports->findBetween($dossier, $from, $to));
        if ([] === $documents) {
            return $sales;
        }
        $accounts = [];
        foreach ($this->articles->findByDossier($dossier) as $article) {
            $accounts[$article->getCode()] = $article->getRevenueAccount();
        }

        foreach ($documents as $document) {
            $customer = $document->getCustomer();
            $sales[] = new EReportingSale(
                $document->getId(),
                (string) $document->getNumber(),
                match ($document->getType()) {
                    SalesDocumentType::CreditNote => EReportingSale::CREDIT_NOTE,
                    SalesDocumentType::Deposit => EReportingSale::DEPOSIT,
                    default => EReportingSale::INVOICE,
                },
                $document->getDate(),
                $customer->getName(),
                $customer->isIndividual(),
                $customer->getCountry(),
                $customer->getVatNumber(),
                $document->getOperationCategory()?->code(),
                self::netOfDeposits($document->getTotals()->vatLines, $document->getDeposits() ?? []),
                array_map(static fn (SalesLine $line): array => [
                    'rate' => $line->rate,
                    'net' => $line->net()->cents,
                    'letter' => self::letter(null === $line->article ? null : ($accounts[$line->article] ?? null)),
                ], $document->getLines()),
            );
        }

        return $sales;
    }

    /** A day of the till: a sale to private customers, its category line by line. */
    private static function tillSale(TillReport $report): EReportingSale
    {
        return new EReportingSale(
            null,
            $report->getNumber(),
            EReportingSale::TILL,
            $report->getDay(),
            'Clientèle de passage',
            true,
            'FR',
            null,
            null,
            $report->vatLines(),
            array_map(static fn (array $sale): array => ['rate' => $sale['rate'], 'net' => $sale['base'], 'letter' => $sale['category']], $report->getSales()),
        );
    }

    /** @return list<EReportingPurchase> */
    public function purchases(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to, RegulatorySnapshot $regulatory): array
    {
        /** @var list<Document> $pieces */
        $pieces = $this->foreignPurchases()
            ->select('p', 't', 'e', 'l', 'a', 'lt', 'j')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->leftJoin('l.thirdParty', 'lt')
            ->andWhere('p.dossier = :dossier')
            ->setParameter('dossier', $dossier)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'))
            ->orderBy('p.documentDate')
            ->addOrderBy('p.id')
            ->getQuery()
            ->getResult();
        if ([] === $pieces) {
            return [];
        }
        $rates = VatBooks::rates($regulatory);
        $euCountries = VatBooks::euCountries($regulatory);

        $purchases = [];
        foreach ($pieces as $piece) {
            $supplier = $piece->getThirdParty();
            $entry = $piece->getEntry();
            if (null === $supplier || null === $entry) {
                continue;
            }
            $fact = VatBooks::fact($entry);
            $items = array_values(array_filter(
                VatEntryReading::read([$fact], $rates, $euCountries)->items,
                static fn (VatItem $item): bool => \in_array($item->operation, [VatOperation::IntraAcquisition, VatOperation::ForeignServices], true),
            ));
            $byRate = [];
            foreach ($items as $item) {
                $rate = null === $item->rate || !isset($rates[$item->rate]) ? '0' : (string) $rates[$item->rate]->multipliedBy(100)->strippedOfTrailingZeros();
                $line = $byRate[$rate] ?? new VatLine($rate, Money::zero(), Money::zero());
                $byRate[$rate] = new VatLine($rate, $line->base->plus(Money::cents($item->base)), $line->vat->plus(Money::cents($item->tax)));
            }
            $operations = array_unique(array_map(static fn (VatItem $item): string => $item->operation->value, $items));
            $purchases[] = new EReportingPurchase(
                $piece->getId(),
                (string) ($piece->getNumber() ?? $entry->getDocument()),
                $piece->getDocumentDate() ?? $entry->getEntryDate(),
                $supplier->getCode(),
                $supplier->getName(),
                $supplier->getCountry(),
                $supplier->getVatNumber(),
                match (true) {
                    \count($operations) > 1 => 'LBPS',
                    [VatOperation::IntraAcquisition->value] === array_values($operations) => 'LB',
                    [VatOperation::ForeignServices->value] === array_values($operations) => 'PS',
                    default => self::chargeCategory(array_map(static fn (VatLineFact $line): string => $line->account, $fact->lines)),
                },
                [] !== $byRate ? array_values($byRate) : $piece->getVatLines(),
            );
        }

        return $purchases;
    }

    /** The posted purchase invoices of a supplier established outside France dated `:from` to `:to`; the dossiers are the caller's to say. */
    private function foreignPurchases(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->from(Document::class, 'p')
            ->join('p.thirdParty', 't')
            ->join('p.entry', 'e')
            ->join('e.lines', 'l')
            ->where('p.type = :purchase')
            ->andWhere('p.state = :posted')
            ->andWhere('p.documentDate BETWEEN :from AND :to')
            ->andWhere("t.country NOT IN ('', 'FR')")
            ->setParameter('purchase', DocumentType::PurchaseInvoice)
            ->setParameter('posted', DocumentState::Posted);
    }

    /** B for 701 to 703 and 707, S for 704 to 706, null otherwise (port, packing, a free line). */
    public static function letter(?string $account): ?string
    {
        $root = null === $account ? '' : substr($account, 0, 3);

        return match (true) {
            \in_array($root, OperationCategories::GOODS, true) => 'B',
            \in_array($root, OperationCategories::SERVICES, true) => 'S',
            default => null,
        };
    }

    /**
     * A final invoice's bases and VAT by rate, less the deposits it deducts (the deposits were reported when
     * issued); a rate a deposit covers whole is dropped.
     *
     * @param list<VatLine>      $vatLines
     * @param list<SalesDeposit> $deposits
     *
     * @return list<VatLine>
     */
    public static function netOfDeposits(array $vatLines, array $deposits): array
    {
        $lines = [];
        foreach ($vatLines as $line) {
            $base = $line->base;
            $vat = $line->vat;
            foreach ($deposits as $deposit) {
                foreach ($deposit->vatLines as $deducted) {
                    if (EReportingTransactions::rateKey($deducted->rate) === EReportingTransactions::rateKey($line->rate)) {
                        $base = $base->minus($deducted->base);
                        $vat = $vat->minus($deducted->vat);
                    }
                }
            }
            if (!$base->isZero() || !$vat->isZero()) {
                $lines[] = new VatLine($line->rate, $base, $vat);
            }
        }

        return $lines;
    }

    /** @param list<string> $accounts */
    private static function chargeCategory(array $accounts): ?string
    {
        $goods = false;
        $services = false;
        foreach ($accounts as $account) {
            if (!str_starts_with($account, '6') && !str_starts_with($account, '2')) {
                continue;
            }
            $isGoods = [] !== array_filter(VatEntryReading::GOODS, static fn (string $root): bool => str_starts_with($account, $root));
            $goods = $goods || $isGoods;
            $services = $services || !$isGoods;
        }

        return match (true) {
            $goods && $services => 'LBPS',
            $goods => 'LB',
            $services => 'PS',
            default => null,
        };
    }
}
