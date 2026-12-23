<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\CompanySize;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\OperationCategory;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Repository\Accounting\EntryRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Banking\Payment\Payments;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\EInvoicing\EReporting\EReportingPeriods;
use App\Service\EInvoicing\OperationCategories;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\EInvoicing\Platform\PaymentByRate;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesEntries;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The year template's life on the simulated platform (step 6.3k, `fixtures/demo/einvoicing.yaml`): the settings
 * that enter the company into the reform on 01/09/2026, every sales invoice of the entries from that day adopted
 * as a validated invoice of the sales module linked to the entry it already has (its lines read from the entry's
 * credits, no amount changes), then the invoices deposited, answered and the e-reporting transmitted by the
 * dossier's date, moved from one event to the next and put back where it was - each gesture through its own door
 * (EInvoicePlatform, EReportingFilings), so that what the template holds is what a student's hands would leave.
 * A firm on VAT on receipts (step 9B.7b) also has the receipts of its entries adopted as payments, without a new
 * entry, declared by 212 and by the payments' e-reporting; one that a public buyer paid less its retention (step 9C.7b)
 * is declared at the amount received.
 * Runs inside the dossier's context; flushes, and clears the entity manager as it goes: the caller reads its dossier again.
 */
final readonly class DemoEInvoicing
{
    /** Events played between two clearings of the entity manager: a flush looks at every entity it manages, and the year's thousands made each of the platform's gestures crawl (step 9B.P: half of the installation). */
    private const int EVENT_BATCH = 20;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntryRepository $entries,
        private SalesDocuments $salesDocuments,
        private EInvoicePlatform $platform,
        private EReportingFilings $filings,
        private Payments $payments,
        private ThirdPartyRepository $thirdParties,
        private DossierContext $context,
    ) {
    }

    public function install(Dossier $dossier, DemoEInvoicingFile $file, DemoEntryFile $entryFile, string $actor, \DateTimeImmutable $at): void
    {
        $end = $dossier->getDossierDate();
        $settings = $this->entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
        $settings->describe(CompanySize::Small, $file->issuingFrom, $file->eReportingFrom, $file->platformName, $file->platformNumber);
        $this->entityManager->persist($settings);
        foreach ($file->nonTaxable as $code) {
            $customer = $this->thirdParties->findOneByCode($dossier, $code) ?? throw new \InvalidArgumentException('einvoicing.yaml : non_taxable : client '.$code.' inconnu.');
            $customer->describe($customer->getCode(), $customer->getKind(), $customer->getName(), true);
            $customer->identify(null, null);
        }
        $this->entityManager->flush();

        $documents = [];
        foreach ($entryFile->entries as $row) {
            $draft = $row['draft'];
            if ('VTE' === $draft->journal && null !== $draft->date && $draft->date >= $file->issuingFrom && str_starts_with($draft->document, 'FV-') && !array_any($draft->lines, static fn (EntryLineDraft $line): bool => \in_array($line->thirdParty, $file->summaries, true))) {
                $documents[$draft->document] = $this->adopt($dossier, $draft, $file, $actor, 'einvoicing.yaml : '.$draft->document);
            }
        }
        $this->entityManager->flush();
        $receipts = $this->adoptReceipts($dossier, $file, $documents);
        foreach ([...$file->toDeposit, ...$file->toCollect] as $number) {
            if (!isset($documents[$number])) {
                throw new \InvalidArgumentException('einvoicing.yaml : '.$number.' n’est pas une facture reprise.');
            }
        }

        /** @var list<array{on: \DateTimeImmutable, rank: int, run: \Closure(Dossier): void}> $events */
        $events = [];
        foreach ($documents as $number => $document) {
            $customer = $document->getCustomer();
            if ($customer->isIndividual() || null === $customer->getSiren() || 'FR' !== $customer->getCountry() || $document->getDate() > $file->depositUntil || \in_array($number, $file->toDeposit, true)) {
                continue;
            }
            $id = $document->getId() ?? throw new \LogicException($number.' was flushed.');
            $events[] = ['on' => $document->getDate(), 'rank' => 0, 'run' => function () use ($id, $number, $actor, $at): void {
                $outcome = $this->platform->deposit($this->document($id), $actor, $at);
                if (!$outcome->isDeposited()) {
                    throw new \InvalidArgumentException('einvoicing.yaml : '.$number.' : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
                }
            }];
            $receipt = $receipts[$number] ?? null;
            if (null !== $receipt && null !== $file->collectUntil && $receipt['on'] <= $file->collectUntil && !\in_array($number, $file->toCollect, true)) {
                $events[] = ['on' => $receipt['on'], 'rank' => 2, 'run' => function () use ($id, $number, $receipt, $actor): void {
                    $einvoice = $this->platform->ofSalesDocument($this->document($id)) ?? throw new \LogicException($number.' : not deposited.');
                    $fault = $this->platform->collect($einvoice, $receipt['on'], PaymentByRate::split($receipt['amount'], $this->platform->totalsByRate($einvoice)), $actor);
                    if (null !== $fault) {
                        throw new \InvalidArgumentException('einvoicing.yaml : '.$number.' : statut 212 : '.$fault->motive);
                    }
                }];
            }
            $steps = $file->exceptions[$number] ?? array_values(array_filter($file->customerAnswers[$customer->getCode()] ?? $file->answers, static fn (array $step): bool => null === $step['until'] || $document->getDate() <= $step['until']));
            foreach ($steps as $step) {
                $on = $document->getDate()->modify('+'.$step['after'].' days');
                if ($on > $end) {
                    continue;
                }
                $events[] = ['on' => $on, 'rank' => 1, 'run' => function () use ($id, $number, $step): void {
                    $einvoice = $this->platform->ofSalesDocument($this->document($id)) ?? throw new \LogicException($number.' : not deposited.');
                    $fault = $this->platform->recordCustomerAnswer($einvoice, $step['status'], $step['reason'], $step['comment']);
                    if (null !== $fault) {
                        throw new \InvalidArgumentException('einvoicing.yaml : '.$number.' : statut '.$step['status']->value.' : '.$fault->motive);
                    }
                }];
            }
        }
        $dossier->moveDate($end, $at);
        foreach (EReportingKind::cases() as $kind) {
            foreach (EReportingPeriods::between($file->eReportingFrom, $end, $this->filings->frequency($dossier, $kind)) as $period) {
                if ($period->end > $file->eReportingUntil || $period->dueOn > $end || $this->filings->content($dossier, $period, [], $kind)->isEmpty()) {
                    continue;
                }
                $late = EReportingKind::Transactions === $kind ? $file->late[$period->key()] ?? 0 : 0;
                $events[] = ['on' => $period->dueOn->modify('+'.$late.' days'), 'rank' => 3, 'run' => function (Dossier $dossier) use ($period, $kind, $actor): void {
                    $this->fileOne($dossier, $period, $kind, $actor);
                }];
            }
        }
        usort($events, static fn (array $a, array $b): int => [$a['on'], $a['rank']] <=> [$b['on'], $b['rank']]);
        $this->entityManager->flush();
        $dossierId = $dossier->getId() ?? throw new \LogicException('The dossier was flushed.');
        foreach (array_chunk($events, self::EVENT_BATCH) as $batch) {
            $this->within($dossierId, function (Dossier $dossier) use ($batch, $at): void {
                foreach ($batch as $event) {
                    $dossier->moveDate($event['on'], $at);
                    $event['run']($dossier);
                    $this->entityManager->flush();
                }
            });
        }
        $this->within($dossierId, function (Dossier $dossier) use ($end, $at): void {
            $dossier->moveDate($end, $at);
            $this->entityManager->flush();
        });
    }

    /**
     * Works on the dossier read again in a cleared entity manager, as the current one.
     *
     * @param \Closure(Dossier): void $work
     */
    private function within(int $dossierId, \Closure $work): void
    {
        $this->entityManager->clear();
        $dossier = $this->entityManager->find(Dossier::class, $dossierId) ?? throw new \LogicException('The dossier is being written.');
        $this->context->within($dossier, static fn () => $work($dossier));
    }

    private function document(int $id): SalesDocument
    {
        return $this->entityManager->find(SalesDocument::class, $id) ?? throw new \LogicException('The invoice was adopted.');
    }

    /**
     * The receipts the entries already carry, made payments of the bank module (Payments::adopt()): each settles its
     * invoice whole.
     *
     * @param array<string, SalesDocument> $documents
     *
     * @return array<string, array{on: \DateTimeImmutable, amount: Money}> an invoice's number => the day it was paid and what was received
     */
    private function adoptReceipts(Dossier $dossier, DemoEInvoicingFile $file, array $documents): array
    {
        $receipts = [];
        foreach ($file->receipts as $reference => $numbers) {
            $where = 'einvoicing.yaml : receipts.'.$reference;
            $entry = $this->entries->findByDocumentReference($dossier, $reference)[0] ?? throw new \InvalidArgumentException($where.' : aucune écriture ne porte ce numéro.');
            foreach ($numbers as $number) {
                $document = $documents[$number] ?? throw new \InvalidArgumentException($where.' : '.$number.' n’est pas une facture reprise.');
                $customer = $document->getCustomer();
                // A customer who pays by direct debit pays an exceptional assignment by transfer (« VIR- »).
                $method = str_starts_with($reference, 'VIR-') ? PaymentMethod::Transfer : $customer->getPaymentMethod();
                $payment = isset($receipts[$number]) ? null : $this->payments->adopt($entry, $method, $customer, $document->getEntry() ?? throw new \LogicException($number.' has no entry.'));
                if (null === $payment) {
                    throw new \InvalidArgumentException($where.' : '.$number.' n’est pas réglée en entier par cette écriture.');
                }
                $receipts[$number] = ['on' => $entry->getEntryDate(), 'amount' => $payment->getAmount()];
            }
        }
        $this->entityManager->flush();

        return $receipts;
    }

    private function fileOne(Dossier $dossier, EReportingPeriod $period, EReportingKind $kind, string $actor): void
    {
        $outcome = $this->filings->file($dossier, $period, $actor, $kind);
        if (null !== $outcome->refusal || [] !== $outcome->faults) {
            throw new \InvalidArgumentException('einvoicing.yaml : e-reporting '.$period->label().' : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
        }
    }

    /**
     * A sales invoice the entries already carry, made a validated invoice of the sales module: one line per revenue
     * credit (the article of its analytic section or of its account, quantity 1), one rate (the entry's VAT, due on
     * the debit or, on 445800, on receipt, over its bases), the category of the lines, its due day the entry's; the entry is linked, nothing is posted again.
     */
    private function adopt(Dossier $dossier, EntryDraft $entry, DemoEInvoicingFile $file, string $actor, string $where): SalesDocument
    {
        $customer = null;
        $due = null;
        $total = 0;
        $base = 0;
        $vat = 0;
        $onReceipts = false;
        $rows = [];
        $accounts = [];
        foreach ($entry->lines as $line) {
            if (str_starts_with($line->account, '411')) {
                $customer = $line->thirdParty;
                $due = $line->dueDate;
                $total = $line->debit->cents;
            } elseif (str_starts_with($line->account, '7')) {
                ['article' => $article, 'designation' => $designation] = $file->articles['701000' === $line->account && '' !== $line->analytic ? $line->analytic : $line->account] ?? throw new \InvalidArgumentException($where.' : compte '.$line->account.' sans article.');
                $rows[] = ['article' => $article, 'designation' => $designation, 'unit' => 'forfait', 'quantity' => '1', 'unitPrice' => FrenchFormat::amount($line->credit), 'discount' => '', 'rate' => ''];
                $base += $line->credit->cents;
                $accounts[] = $line->account;
            } elseif (str_starts_with($line->account, '4457') || SalesEntries::VAT_ON_RECEIPTS === $line->account) {
                $vat += $line->credit->cents;
                $onReceipts = $onReceipts || SalesEntries::VAT_ON_RECEIPTS === $line->account;
            }
        }
        if (null === $customer || '' === $customer || [] === $rows || $total !== $base + $vat) {
            throw new \InvalidArgumentException($where.' : une écriture de vente d’un client, des produits et une TVA qui font le total sont attendus.');
        }
        $rate = match (true) {
            0 === $vat => '0',
            (int) round($base * 0.2) === $vat => '20',
            (int) round($base * 0.1) === $vat => '10',
            default => throw new \InvalidArgumentException($where.' : la TVA n’est ni à 20 % ni à 10 % des bases.'),
        };
        $isService = static fn (string $account): bool => \in_array(substr($account, 0, 3), OperationCategories::SERVICES, true);
        $services = array_any($accounts, $isService);
        $goods = !array_all($accounts, $isService);
        $draft = new SalesDocumentDraft();
        $draft->customer = $customer;
        $draft->date = ($entry->date ?? throw new \LogicException($where.' : une date est attendue.'))->format('Y-m-d');
        $draft->dueDate = $due?->format('Y-m-d') ?? '';
        $draft->reference = $file->references[$customer] ?? '';
        $draft->vatOnReceipts = $onReceipts;
        $draft->operationCategory = ($goods && $services ? OperationCategory::Both : ($services ? OperationCategory::Services : OperationCategory::Goods))->value;
        $draft->readLines(array_map(static fn (array $row): array => [...$row, 'rate' => $rate], $rows));
        $fields = $this->salesDocuments->check($draft, $dossier, SalesDocumentType::Invoice) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $draft->errors));
        $document = $this->salesDocuments->create($dossier, SalesDocumentType::Invoice, $fields, $actor);
        $document->markValidated($entry->document, SalesDocuments::print($document->getCustomer()), $due, [], $this->salesDocuments->category($document), $this->salesDocuments->debitsOption($document));
        $document->recordHistory('validated', $document->getDate(), $actor, \sprintf('Validation sous le numéro %s', $entry->document));
        $document->linkEntry($this->entryOf($dossier, $entry->document, $where));

        return $document;
    }

    private function entryOf(Dossier $dossier, string $number, string $where): Entry
    {
        foreach ($this->entries->findByDocumentReference($dossier, $number) as $entry) {
            if ('VTE' === $entry->getJournal()->getCode()) {
                return $entry;
            }
        }

        throw new \InvalidArgumentException($where.' : aucune écriture de vente ne porte ce numéro.');
    }
}
