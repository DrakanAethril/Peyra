<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Sales\SalesDocument;
use App\Entity\Sales\TillReport;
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
use App\Service\Document\VatLine;
use App\Service\Dossier\DossierContext;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\EInvoicing\EReporting\EReportingPeriods;
use App\Service\EInvoicing\EReporting\EReportingTransactions;
use App\Service\EInvoicing\OperationCategories;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\EInvoicing\Platform\PaymentByRate;
use App\Service\Sales\SalesDeposit;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocumentFields;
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
 * is declared at the amount received. A hotel (step 9D.B) has its deposits received adopted as deposit invoices the final
 * ones deduct, and the days of its till kept for the e-reporting (TillReport), each week's worth checked against its entry. A shop
 * (step 9E.C2) sells one account at two rates: the article is then the one of the rate the entry's line is labelled with.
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
        $deposits = [];
        foreach ($entryFile->entries as $row) {
            $advance = $file->advances[$row['draft']->document] ?? null;
            if (null !== $advance) {
                $where = 'einvoicing.yaml : advances.'.$row['draft']->document;
                $day = $row['draft']->date ?? throw new \InvalidArgumentException($where.' : une date est attendue.');
                $deposit = new SalesDeposit($row['draft']->document, $day, self::depositLines($row['draft'], $where), false);
                if (null !== $advance['invoice']) {
                    $deposits[$advance['invoice']][] = $deposit;
                }
                if ($day >= $file->issuingFrom) {
                    $documents[$deposit->number] = $this->adoptDeposit($dossier, $row['draft'], $deposit, $advance['designation'], $advance['category'], $actor, $where);
                }
            }
        }
        foreach ($entryFile->entries as $row) {
            $draft = $row['draft'];
            if ('VTE' === $draft->journal && null !== $draft->date && $draft->date >= $file->issuingFrom && str_starts_with($draft->document, 'FV-') && !array_any($draft->lines, static fn (EntryLineDraft $line): bool => \in_array($line->thirdParty, $file->summaries, true))) {
                $documents[$draft->document] = $this->adopt($dossier, $draft, $file, $deposits[$draft->document] ?? [], $actor, 'einvoicing.yaml : '.$draft->document);
                unset($deposits[$draft->document]);
            }
        }
        if ([] !== $deposits) {
            throw new \InvalidArgumentException('einvoicing.yaml : advances : '.implode(', ', array_keys($deposits)).' n’est pas une facture reprise.');
        }
        $this->installTillReports($dossier, $file);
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
     * the debit or, on 445800, on receipt, over its bases) or each article's own when the file gives it, the category of the
     * lines, its due day the entry's; the entry is linked, nothing is posted again.
     *
     * @param list<SalesDeposit> $deposits those it deducts
     */
    private function adopt(Dossier $dossier, EntryDraft $entry, DemoEInvoicingFile $file, array $deposits, string $actor, string $where): SalesDocument
    {
        $customer = null;
        $due = null;
        $total = 0;
        $base = 0;
        $vat = 0;
        $onReceipts = false;
        $rows = [];
        $rates = [];
        $bases = [];
        $services = $goods = false;
        foreach ($entry->lines as $line) {
            if (str_starts_with($line->account, '411')) {
                $customer = $line->thirdParty;
                $due = $line->dueDate;
                $total = $line->debit->cents;
            } elseif (str_starts_with($line->account, '7')) {
                ['article' => $article, 'designation' => $designation, 'rate' => $rate, 'category' => $category] = $file->articleOf('701000' === $line->account && '' !== $line->analytic ? $line->analytic : $line->account, $line->label) ?? throw new \InvalidArgumentException($where.' : compte '.$line->account.' sans article.');
                $rows[] = ['article' => $article, 'designation' => $designation, 'unit' => 'forfait', 'quantity' => '1', 'unitPrice' => FrenchFormat::amount($line->credit), 'discount' => '', 'rate' => ''];
                $base += $line->credit->cents;
                $rates[] = $rate;
                $bases[$rate ?? ''] = ($bases[$rate ?? ''] ?? 0) + $line->credit->cents;
                $category ??= \in_array(substr($line->account, 0, 3), OperationCategories::SERVICES, true) ? OperationCategory::Services : OperationCategory::Goods;
                $services = $services || OperationCategory::Goods !== $category;
                $goods = $goods || OperationCategory::Services !== $category;
            } elseif (str_starts_with($line->account, '4457') || SalesEntries::VAT_ON_RECEIPTS === $line->account) {
                $vat += $line->credit->cents;
                $onReceipts = $onReceipts || SalesEntries::VAT_ON_RECEIPTS === $line->account;
            }
        }
        if (null === $customer || '' === $customer || [] === $rows || $total !== $base + $vat) {
            throw new \InvalidArgumentException($where.' : une écriture de vente d’un client, des produits et une TVA qui font le total sont attendus.');
        }
        if (!\in_array(null, $rates, true)) {
            $expected = array_sum(array_map(EReportingTransactions::vatOf(...), $bases, array_map(strval(...), array_keys($bases))));
            if ($expected !== $vat) {
                throw new \InvalidArgumentException($where.' : la TVA n’est pas celle des taux de ses articles.');
            }
        }
        $rate = match (true) {
            !\in_array(null, $rates, true) => null,
            0 === $vat => '0',
            (int) round($base * 0.2) === $vat => '20',
            (int) round($base * 0.1) === $vat => '10',
            default => throw new \InvalidArgumentException($where.' : la TVA n’est ni à 20 % ni à 10 % des bases.'),
        };
        $draft = new SalesDocumentDraft();
        $draft->customer = $customer;
        $draft->date = ($entry->date ?? throw new \LogicException($where.' : une date est attendue.'))->format('Y-m-d');
        $draft->dueDate = $due?->format('Y-m-d') ?? '';
        $draft->reference = $file->references[$customer] ?? '';
        $draft->vatOnReceipts = $onReceipts;
        $draft->operationCategory = ($goods && $services ? OperationCategory::Both : ($services ? OperationCategory::Services : OperationCategory::Goods))->value;
        $draft->readLines(array_map(static fn (array $row, ?string $own): array => [...$row, 'rate' => $rate ?? $own ?? ''], $rows, $rates));
        $fields = $this->salesDocuments->check($draft, $dossier, SalesDocumentType::Invoice) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $draft->errors));

        return $this->validated($dossier, SalesDocumentType::Invoice, $fields, $entry, $due, $deposits, $actor, $where);
    }

    /**
     * A deposit the entries already received (its bases on 419100, its VAT collected the same day), made the validated
     * deposit invoice the law asks for (CGI, art. 289, I-1-c), one line per rate; the bank's entry is linked.
     */
    private function adoptDeposit(Dossier $dossier, EntryDraft $entry, SalesDeposit $deposit, string $designation, OperationCategory $category, string $actor, string $where): SalesDocument
    {
        $draft = new SalesDocumentDraft();
        foreach ($entry->lines as $line) {
            $draft->customer = str_starts_with($line->account, SalesEntries::CUSTOMER_ADVANCES) ? $line->thirdParty : $draft->customer;
        }
        $draft->date = $draft->dueDate = $deposit->date->format('Y-m-d');
        $draft->operationCategory = $category->value;
        $draft->readLines(array_map(static fn (VatLine $line): array => ['designation' => \sprintf('%s, part à %s', $designation, FrenchFormat::percent($line->rate)), 'unit' => 'forfait', 'quantity' => '1', 'unitPrice' => FrenchFormat::amount($line->base), 'rate' => $line->rate], $deposit->vatLines));
        $fields = $this->salesDocuments->check($draft, $dossier, SalesDocumentType::Deposit) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $draft->errors));

        return $this->validated($dossier, SalesDocumentType::Deposit, $fields, $entry, $deposit->date, [], $actor, $where);
    }

    /** @param list<SalesDeposit> $deposits */
    private function validated(Dossier $dossier, SalesDocumentType $type, SalesDocumentFields $fields, EntryDraft $entry, ?\DateTimeImmutable $due, array $deposits, string $actor, string $where): SalesDocument
    {
        $document = $this->salesDocuments->create($dossier, $type, $fields, $actor);
        $document->markValidated($entry->document, SalesDocuments::print($document->getCustomer()), $due, $deposits, $this->salesDocuments->category($document), $this->salesDocuments->debitsOption($document));
        $document->recordHistory('validated', $document->getDate(), $actor, \sprintf('Validation sous le numéro %s', $entry->document));
        $document->linkEntry($this->entryOf($dossier, $entry->document, $entry->journal, $where));

        return $document;
    }

    /**
     * What a deposit's entry received by rate: each 419100 credited, the VAT credited after it in the same order.
     *
     * @return list<VatLine>
     */
    private static function depositLines(EntryDraft $entry, string $where): array
    {
        $bases = $vats = [];
        foreach ($entry->lines as $line) {
            if (str_starts_with($line->account, SalesEntries::CUSTOMER_ADVANCES)) {
                $bases[] = $line->credit;
            } elseif (str_starts_with($line->account, '4457')) {
                $vats[] = $line->credit;
            }
        }
        $lines = [];
        foreach ($bases as $index => $base) {
            $vat = $vats[$index] ?? Money::zero();
            $rate = array_find(['20', '10', '5.5'], static fn (string $rate): bool => EReportingTransactions::vatOf($base->cents, $rate) === $vat->cents);
            $lines[] = new VatLine($rate ?? throw new \InvalidArgumentException($where.' : une base sur 419100 et sa TVA par taux sont attendues.'), $base, $vat);
        }

        return [] !== $lines && \count($vats) === \count($bases) ? $lines : throw new \InvalidArgumentException($where.' : une base sur 419100 et sa TVA par taux sont attendues.');
    }

    /**
     * The days of the till, their VAT computed rate by rate on each day's sales; together, those of one entry make its
     * revenue, account by account, its VAT and what it holds for others, to the cent.
     */
    private function installTillReports(Dossier $dossier, DemoEInvoicingFile $file): void
    {
        $byEntry = [];
        foreach ($file->tillReports as $day) {
            $byEntry[$day['entry']][] = $day;
        }
        foreach ($byEntry as $reference => $days) {
            $where = 'einvoicing.yaml : till_reports : '.$reference;
            $entry = $this->entryOf($dossier, $reference, 'VTE', $where);
            $revenue = [];
            $total = 0;
            foreach ($entry->getLines() as $line) {
                $number = $line->getAccount()->getNumber();
                if (str_starts_with($number, '7')) {
                    $revenue[$number] = ($revenue[$number] ?? 0) + $line->getCredit()->cents;
                }
                $total += $line->getCredit()->cents;
            }
            foreach ($days as $day) {
                $bases = [];
                foreach ($day['sales'] as $sold => $amount) {
                    $article = $file->articles[$sold] ?? null;
                    $account = explode('@', (string) $sold)[0];
                    $category = $article['category'] ?? null;
                    if (null === $article || null === $article['rate'] || null === $category || OperationCategory::Both === $category) {
                        throw new \InvalidArgumentException($where.' : le compte '.$sold.' attend un article, son taux et sa catégorie.');
                    }
                    $bases[$category->code()][$article['rate']] = ($bases[$category->code()][$article['rate']] ?? 0) + $amount->cents;
                    $revenue[$account] = ($revenue[$account] ?? 0) - $amount->cents;
                    $total -= $amount->cents;
                }
                $sales = [];
                foreach ($bases as $code => $byRate) {
                    foreach ($byRate as $rate => $base) {
                        $vat = EReportingTransactions::vatOf($base, (string) $rate);
                        $sales[$code][] = new VatLine((string) $rate, Money::cents($base), Money::cents($vat));
                        $total -= $vat;
                    }
                }
                $total -= $day['for_others']->cents;
                $this->entityManager->persist(new TillReport($dossier, $day['number'], $day['date'], $sales, $day['for_others'], $entry));
            }
            if (0 !== $total || [] !== array_filter($revenue)) {
                throw new \InvalidArgumentException($where.' : les tickets de l’écriture ne font pas ses produits, sa TVA et ce qu’elle doit à d’autres.');
            }
        }
    }

    private function entryOf(Dossier $dossier, string $number, string $journal, string $where): Entry
    {
        foreach ($this->entries->findByDocumentReference($dossier, $number) as $entry) {
            if ($journal === $entry->getJournal()->getCode()) {
                return $entry;
            }
        }

        throw new \InvalidArgumentException($where.' : aucune écriture du journal '.$journal.' ne porte ce numéro.');
    }
}
