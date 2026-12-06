<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoicingSettings;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\CompanySize;
use App\Enum\EInvoicing\OperationCategory;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Accounting\EntryRepository;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\EReporting\EReportingPeriod;
use App\Service\EInvoicing\EReporting\EReportingPeriods;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Shared\FrenchFormat;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The year template's life on the simulated platform (step 6.3k, `fixtures/demo/einvoicing.yaml`): the settings
 * that enter the company into the reform on 01/09/2026, every sales invoice of the entries from that day adopted
 * as a validated invoice of the sales module linked to the entry it already has (its lines read from the entry's
 * credits, no amount changes), then the invoices deposited, answered and the e-reporting transmitted by the
 * dossier's date, moved from one event to the next and put back where it was - each gesture through its own door
 * (EInvoicePlatform, EReportingFilings), so that what the template holds is what a student's hands would leave.
 * Runs inside the dossier's context; flushes.
 */
final readonly class DemoEInvoicing
{
    /** The article each analytic section of the revenue is sold under, and the ones of the other revenue accounts. */
    private const array ARTICLES = [
        'FENETRES' => ['PF001', 'Fenêtres chêne, fourniture'],
        'PORTES' => ['PF006', 'Portes et blocs-portes, fourniture'],
        'ESCALIERS' => ['PF009', 'Escalier chêne, fourniture'],
        'VOLETS' => ['PF008', 'Volets battants mélèze, fourniture'],
        'AGENCEMENT' => ['PF013', 'Agencement chêne, fourniture'],
        '701000' => ['PF001', 'Menuiseries bois, fourniture'],
        '704000' => ['SV001', 'Pose et installation'],
        '706000' => ['SV006', 'Métré et étude technique'],
        '708500' => ['DV001', 'Port et emballage'],
        '708800' => ['DV002', 'Chutes de bois et bois de chauffage'],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private EntryRepository $entries,
        private SalesDocuments $salesDocuments,
        private EInvoicePlatform $platform,
        private EReportingFilings $filings,
    ) {
    }

    public function install(Dossier $dossier, DemoEInvoicingFile $file, DemoEntryFile $entryFile, string $actor, \DateTimeImmutable $at): void
    {
        $end = $dossier->getDossierDate();
        $settings = $this->entityManager->getRepository(EInvoicingSettings::class)->findOneBy(['dossier' => $dossier]) ?? new EInvoicingSettings($dossier);
        $settings->describe(CompanySize::Small, $file->issuingFrom, $file->eReportingFrom, $file->platformName, $file->platformNumber);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();

        $documents = [];
        foreach ($entryFile->entries as $row) {
            $draft = $row['draft'];
            if ('VTE' === $draft->journal && null !== $draft->date && $draft->date >= $file->issuingFrom && str_starts_with($draft->document, 'FV-')) {
                $documents[$draft->document] = $this->adopt($dossier, $draft, $actor, 'einvoicing.yaml : '.$draft->document);
            }
        }
        $this->entityManager->flush();

        /** @var list<array{on: \DateTimeImmutable, rank: int, run: \Closure(): void}> $events */
        $events = [];
        foreach ($documents as $number => $document) {
            $customer = $document->getCustomer();
            if ($customer->isIndividual() || null === $customer->getSiren() || 'FR' !== $customer->getCountry() || $document->getDate() > $file->depositUntil) {
                continue;
            }
            $events[] = ['on' => $document->getDate(), 'rank' => 0, 'run' => function () use ($document, $number, $actor, $at): void {
                $outcome = $this->platform->deposit($document, $actor, $at);
                if (!$outcome->isDeposited()) {
                    throw new \InvalidArgumentException('einvoicing.yaml : '.$number.' : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
                }
            }];
            $steps = $file->exceptions[$number] ?? array_values(array_filter($file->answers, static fn (array $step): bool => null === $step['until'] || $document->getDate() <= $step['until']));
            foreach ($steps as $step) {
                $on = $document->getDate()->modify('+'.$step['after'].' days');
                if ($on > $end) {
                    continue;
                }
                $events[] = ['on' => $on, 'rank' => 1, 'run' => function () use ($document, $number, $step): void {
                    $einvoice = $this->platform->ofSalesDocument($document) ?? throw new \LogicException($number.' : not deposited.');
                    $fault = $this->platform->recordCustomerAnswer($einvoice, $step['status'], $step['reason'], $step['comment']);
                    if (null !== $fault) {
                        throw new \InvalidArgumentException('einvoicing.yaml : '.$number.' : statut '.$step['status']->value.' : '.$fault->motive);
                    }
                }];
            }
        }
        $dossier->moveDate($end, $at);
        foreach (EReportingPeriods::between($file->eReportingFrom, $end, $this->filings->frequency($dossier)) as $period) {
            if ($period->end > $file->eReportingUntil || $period->dueOn > $end || $this->filings->content($dossier, $period, [])->isEmpty()) {
                continue;
            }
            $on = $period->dueOn->modify('+'.($file->late[$period->key()] ?? 0).' days');
            $events[] = ['on' => $on, 'rank' => 2, 'run' => function () use ($dossier, $period, $actor): void {
                $this->fileOne($dossier, $period, $actor);
            }];
        }
        usort($events, static fn (array $a, array $b): int => [$a['on'], $a['rank']] <=> [$b['on'], $b['rank']]);
        foreach ($events as $event) {
            $dossier->moveDate($event['on'], $at);
            $event['run']();
            $this->entityManager->flush();
        }
        $dossier->moveDate($end, $at);
        $this->entityManager->flush();
    }

    private function fileOne(Dossier $dossier, EReportingPeriod $period, string $actor): void
    {
        $outcome = $this->filings->file($dossier, $period, $actor);
        if (null !== $outcome->refusal || [] !== $outcome->faults) {
            throw new \InvalidArgumentException('einvoicing.yaml : e-reporting '.$period->label().' : '.($outcome->refusal ?? implode(' ', array_map(static fn ($fault): string => $fault->code.' '.$fault->motive, $outcome->faults))));
        }
    }

    /**
     * A sales invoice the entries already carry, made a validated invoice of the sales module: one line per revenue
     * credit (the article of its analytic section or of its account, quantity 1), one rate (the entry's VAT over its
     * bases), the category of the lines, its due day the entry's; the entry is linked, nothing is posted again.
     */
    private function adopt(Dossier $dossier, EntryDraft $entry, string $actor, string $where): SalesDocument
    {
        $customer = null;
        $due = null;
        $total = 0;
        $base = 0;
        $vat = 0;
        $rows = [];
        $accounts = [];
        foreach ($entry->lines as $line) {
            if (str_starts_with($line->account, '411')) {
                $customer = $line->thirdParty;
                $due = $line->dueDate;
                $total = $line->debit->cents;
            } elseif (str_starts_with($line->account, '7')) {
                [$article, $designation] = self::ARTICLES['701000' === $line->account && '' !== $line->analytic ? $line->analytic : $line->account] ?? throw new \InvalidArgumentException($where.' : compte '.$line->account.' sans article.');
                $rows[] = ['article' => $article, 'designation' => $designation, 'unit' => 'forfait', 'quantity' => '1', 'unitPrice' => FrenchFormat::amount($line->credit), 'discount' => '', 'rate' => ''];
                $base += $line->credit->cents;
                $accounts[] = $line->account;
            } elseif (str_starts_with($line->account, '4457')) {
                $vat += $line->credit->cents;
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
        $goods = [] !== array_filter($accounts, static fn (string $account): bool => !\in_array($account, ['704000', '706000'], true));
        $services = [] !== array_filter($accounts, static fn (string $account): bool => \in_array($account, ['704000', '706000'], true));
        $draft = new SalesDocumentDraft();
        $draft->customer = $customer;
        $draft->date = ($entry->date ?? throw new \LogicException($where.' : une date est attendue.'))->format('Y-m-d');
        $draft->dueDate = $due?->format('Y-m-d') ?? '';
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
