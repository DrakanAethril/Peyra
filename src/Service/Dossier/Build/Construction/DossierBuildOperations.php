<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Entry;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Inventory\StockMovement;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\JournalType;
use App\Enum\Assets\DisposalKind;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Inventory\StockMovementKind;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\EntryTemplateRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Chart\AccountDraft;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Chart\AccountSheet;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Template\TemplateCall;
use App\Service\Assets\Disposal\DisposalDraft;
use App\Service\Assets\FixedAssetDisposals;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Assets\FixedAssetRules;
use App\Service\Assets\FixedAssetSheet;
use App\Service\Banking\BankingRefused;
use App\Service\Banking\Payment\OpenInvoice;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Banking\Reconciliation\BankLineEntry;
use App\Service\Document\Generator\InvoiceGenerator;
use App\Service\Document\Generator\PreparedInvoice;
use App\Service\Document\Processing\PieceProposals;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\BuildOperation;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Dossier\Build\Validation\BuildRehearsal;
use App\Service\Dossier\Demo\DemoFixedAssetFile;
use App\Service\Inventory\Stock\StockCountLine;
use App\Service\Inventory\Stock\StockCountRefused;
use App\Service\Inventory\Stock\StockCounts;
use App\Service\Inventory\Stock\StockMovementDraft;
use App\Service\Inventory\Stock\StockMovements;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesPosting;
use App\Service\Sales\SalesRefused;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Installs a chunk `operations` (conception § 17.3.4, step 10.7a) into the template, in its author's name, through the
 * doors of the screens, inside the template's context, in the validator's order (by date, then as written). Every entry
 * goes to the brouillard - validated with its month at assembly (§ 17.5.3, step 10.8). Nothing here computes an amount:
 *
 * - `purchase`, `purchase_credit`: the generator of pièces computes the invoice (InvoiceGenerator::prepare(), its due
 *   date from the supplier's terms when none is given); its entry goes through the gateway as the pièces' screen would
 *   (module Documents): each line's amount on its account, the VAT of each rate on 445660 - and on 445200 too when it is
 *   self-assessed, the supplier then credited the amount excluding tax -, the supplier on its collective with the due
 *   date. A tracked article enters the stock at its line's price (StockMovements), a credit note takes it out. The pièce
 *   itself is printed later, by the print pass (DossierBuildPrinting), when `paper` asks for it.
 * - `sale`, `sale_credit`: a commercial document (SalesDocuments) - a credit note made from the invoice it credits -,
 *   validated, hence numbered in the dossier's numbering, and its entry written by SalesPosting; a tracked article leaves
 *   the stock (comes back for a credit note). Its PDF is the sales screen's, rendered on demand: nothing to print.
 * - `settlement`: Payments, for the amount the validator computed (BuildPreview::settlementAt()), on the bank's or the
 *   till's journal, allocated to the invoices it names - their lettering comes with the assembly, once validated.
 * - `bank`: the entry a statement line asks for (BankLineEntry), unless `booked` is false - the statement of step 10.8
 *   then carries it alone.
 * - `transfer`: two entries through 580000, one in each journal - in the reference copy since step 10.Q, still opened
 *   in the plan (AccountSheet) for a template made before it.
 * - `entry`: the Ledger, as typed.
 *
 * Step 10.7b, the other natures; where an amount depends on what the chunks before left, it is the validator's
 * (BuildPreview::amountsAt()):
 *
 * - `asset`: the invoice prepared like a purchase's, the fiche (FixedAssetSheet) at its HT and VAT, with the proposed
 *   depreciation account when none is given, and its acquisition entry (FixedAssetPostings, VAT on 44562); its pièce
 *   printed like a purchase's.
 * - `cash_sales`: one entry in the till's journal (or, by card, the first bank's): each taking split by BankLineEntry.
 * - `advance`: the bank line on 419100 or 409100 with its third party, split by BankLineEntry at the validator's rate.
 * - `settlement`: the advances it imputes first (419100 / 409100 against the collective, their VAT given back, in the
 *   general journal under the invoice's number), then the payment, then the cash discount (665000 or 765000 and its VAT,
 *   in the sales or purchases journal, ESC-…).
 * - `asset_disposal`: FixedAssetDisposals (its VAT at the normal rate when the asset's was deducted), then its entry
 *   (FixedAssetPostings).
 * - `loan`: its release, the bank against the loan's account (EMP-…); its installments are the assembly's (10.8).
 * - `capital`: the standard templates CAPSOUS, CAPLIBN (in the bank's journal) and CAPVERS.
 * - `allocation`: AFFRES (a profit) or AFFPERTE (a loss), its lines the validator's.
 * - `bad_debt`: 654000 and 445710 against the receivable's collective (IRR-…).
 * - `tax_notice`: the notice (635110, 635120 or 635800 against 447000), then its payment at its due date.
 * - `stock_count`: an inventory of the main storage place (StockCounts), counted and validated.
 * - `dividends_paid` is refused by the validator: Peyra has no calculation of the levies (accounting.not_computed).
 */
final readonly class DossierBuildOperations
{
    /** Internal transfers (« virements internes »). */
    public const string TRANSFERS = '580000';
    /** TVA due intracommunautaire: the VAT a buyer self-assesses (VatEntryReading reads 4452). */
    public const string SELF_ASSESSED_VAT = '445200';
    /** Accounts the natures of step 10.7b write on, opened in the plan when the reference chart did not give them. */
    private const array ACCOUNTS = [
        '409100' => 'Fournisseurs - Avances et acomptes versés sur commandes',
        '419100' => 'Clients - Avances et acomptes reçus sur commandes',
        '447000' => 'Autres impôts, taxes et versements assimilés',
        '635110' => 'Contribution économique territoriale',
        '635120' => 'Taxes foncières',
        '635800' => 'Autres droits',
        '654000' => 'Pertes sur créances irrécouvrables',
        '665000' => 'Escomptes accordés',
        '765000' => 'Escomptes obtenus',
        self::TRANSFERS => 'Virements internes',
    ];
    private const array TAX_ACCOUNTS = ['cfe' => '635110', 'property_tax' => '635120', 'other' => '635800'];
    private const array TAX_DOCUMENTS = ['cfe' => 'CFE', 'property_tax' => 'TF', 'other' => 'IMP'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private JournalRepository $journals,
        private AccountRepository $accounts,
        private AccountSheet $accountSheet,
        private ThirdPartyRepository $thirdParties,
        private ArticleRepository $articles,
        private EntryRepository $entries,
        private SalesDocumentRepository $salesDocuments,
        private InvoiceGenerator $invoices,
        private AccountingGateway $gateway,
        private Ledger $ledger,
        private StockMovements $stockMovements,
        private SalesDocuments $sales,
        private SalesPosting $salesPosting,
        private Payments $payments,
        private EntryTemplateRepository $entryTemplates,
        private FixedAssetRepository $fixedAssets,
        private FixedAssetSheet $fixedAssetSheet,
        private FixedAssetPostings $fixedAssetPostings,
        private FixedAssetDisposals $fixedAssetDisposals,
        private StockCounts $stockCounts,
        private AssistanceLevels $assistanceLevels,
    ) {
    }

    /**
     * @param array<string, string> $refs the sales' numbers by `ref`, of the chunks installed before
     *
     * @return array{refs: array<string, string>, prints: int} the sales' numbers this chunk gave, and its pièces to print
     *
     * @throws DossierBuildInstallFailed
     */
    public function install(Dossier $template, OperationsChunk $chunk, BuildPreview $preview, User $by, array $refs): array
    {
        $operations = $chunk->operations;
        $order = array_keys($operations);
        usort($order, static fn (int $a, int $b): int => [$operations[$a]->date, $a] <=> [$operations[$b]->date, $b]);

        $made = [];
        $prints = 0;
        $documents = [];
        foreach ($order as $i) {
            $operation = $operations[$i];
            $at = 'operations['.$i.']';
            switch ($operation->kind) {
                case BuildOperationKind::Purchase:
                case BuildOperationKind::PurchaseCredit:
                    $this->purchase($template, $operation, $by);
                    $prints += $operation->facts->bool('paper') ? 1 : 0;
                    break;
                case BuildOperationKind::Asset:
                    $this->asset($template, $operation, $by);
                    $prints += $operation->facts->bool('paper') ? 1 : 0;
                    break;
                case BuildOperationKind::Sale:
                case BuildOperationKind::SaleCredit:
                    $number = $this->sale($template, $operation, $by, $refs + $made);
                    if (null !== $operation->ref) {
                        $made[$operation->ref] = $number;
                    }
                    break;
                case BuildOperationKind::Settlement:
                    $this->settlement($template, $operation, $preview, $at, $by, $refs + $made);
                    break;
                case BuildOperationKind::Bank:
                    $this->bank($template, $operation, $by, $documents);
                    break;
                case BuildOperationKind::Transfer:
                    $this->transfer($template, $operation, $by, $documents);
                    break;
                case BuildOperationKind::Entry:
                    $this->entry($template, $operation, $by);
                    break;
                case BuildOperationKind::CashSales:
                    $this->cashSales($template, $operation, $preview, $at, $by, $documents);
                    break;
                case BuildOperationKind::Advance:
                    $this->advance($template, $operation, $preview, $at, $by, $documents);
                    break;
                case BuildOperationKind::AssetDisposal:
                    $this->disposal($template, $operation, $by);
                    break;
                case BuildOperationKind::Loan:
                    $this->loan($template, $operation, $by);
                    break;
                case BuildOperationKind::Capital:
                    $this->capital($template, $operation, $by, $documents);
                    break;
                case BuildOperationKind::Allocation:
                    $this->allocation($template, $operation, $preview, $at, $by);
                    break;
                case BuildOperationKind::BadDebt:
                    $this->badDebt($template, $operation, $preview, $at, $by, $refs + $made);
                    break;
                case BuildOperationKind::TaxNotice:
                    $this->taxNotice($template, $operation, $by);
                    break;
                case BuildOperationKind::StockCount:
                    $this->stockCount($template, $operation, $by);
                    break;
                case BuildOperationKind::DividendsPaid:
                    throw new \LogicException('The validator refuses `dividends_paid` (accounting.not_computed).');
            }
            $this->entityManager->flush();
        }

        return ['refs' => $made, 'prints' => $prints];
    }

    /**
     * The order the generator of pièces prints a purchase from: the print pass asks it again, the same way.
     */
    public function prepare(Dossier $template, BuildOperation $operation): PreparedInvoice
    {
        $facts = $operation->facts;
        $order = BuildRehearsal::invoiceOrder($facts, $operation->date, BuildOperationKind::PurchaseCredit === $operation->kind, $this->articleTexts($template, $facts));

        return $this->invoices->prepare($template, $order) ?? throw DossierBuildInstallFailed::door(self::purchaseName($operation), $order->errors);
    }

    /** The entry a purchase (or a fixed asset's acquisition) of the construction wrote: its number, in a purchases journal, on its supplier. */
    public function purchaseEntryOf(Dossier $template, BuildOperation $operation): ?Entry
    {
        $supplier = $this->thirdParties->findOneByCode($template, $operation->facts->text('supplier'));
        foreach ($this->entries->findByDocumentReference($template, $operation->facts->text('number')) as $entry) {
            if (JournalType::Purchases !== $entry->getJournal()->getType()) {
                continue;
            }
            foreach ($entry->getLines() as $line) {
                if (null !== $supplier && $line->getThirdParty()?->getId() === $supplier->getId()) {
                    return $entry;
                }
            }
        }

        return null;
    }

    private function purchase(Dossier $template, BuildOperation $operation, User $by): void
    {
        $facts = $operation->facts;
        $what = self::purchaseName($operation);
        $credit = BuildOperationKind::PurchaseCredit === $operation->kind;
        $invoice = $this->prepare($template, $operation);
        $supplier = $invoice->supplier;
        $collective = $supplier->getAccount()?->getNumber() ?? throw DossierBuildInstallFailed::door($what, [\sprintf('le fournisseur %s n’est tenu sur aucun compte.', $supplier->getCode())]);
        $printed = $invoice->printed;
        $selfAssessed = null !== $facts->optionalText('vat_category');
        // An invoice puts the expense on the debit, a credit note on the credit.
        $expenseOnDebit = !$credit;

        $expenses = [];
        foreach ($facts->records('lines') as $j => $line) {
            $amount = $printed->lines[$j]['amount'] ?? throw new \LogicException('The generator prints every line of the order.');
            $account = $line->text('account');
            $expenses[$account] = ($expenses[$account] ?? Money::zero())->plus($amount);
        }
        $label = mb_substr(trim($supplier->getName().' '.$facts->text('number')), 0, 250);
        $lines = [];
        foreach ($expenses as $account => $amount) {
            $lines[] = self::line((string) $account, '', $amount, $expenseOnDebit);
        }
        foreach ($printed->vatLines as $vat) {
            if ($vat->vat->isZero()) {
                continue;
            }
            $lines[] = self::line(PieceProposals::DEDUCTIBLE_VAT, '', $vat->vat, $expenseOnDebit);
            if ($selfAssessed) {
                $lines[] = self::line(self::SELF_ASSESSED_VAT, '', $vat->vat, !$expenseOnDebit);
            }
        }
        // A VAT self-assessed is not billed: the supplier is owed the amount excluding tax.
        $total = $selfAssessed ? $printed->totalExcludingTax : $printed->totalIncludingTax;
        $lines[] = self::line($collective, $supplier->getCode(), $total, !$expenseOnDebit, $credit ? null : $printed->dueDate);

        $journal = $this->journals->findByType($template, JournalType::Purchases)[0] ?? throw DossierBuildInstallFailed::door($what, ['le modèle n’a pas de journal des achats.']);
        $number = $facts->text('number');
        $this->record($template, AccountingModule::Documents, new EntryDraft($journal->getCode(), $operation->date, $number, $label, $lines), $number, $by, $what);

        foreach ($facts->records('lines') as $line) {
            $article = $line->optionalText('article');
            if (null !== $article) {
                $this->stock($template, $credit ? StockMovementKind::Exit : StockMovementKind::Entry, $article, $operation->date, (string) $line->decimal('quantity'), $line->money('price'), \sprintf('%s %s', $credit ? 'Avoir' : 'Facture', $number), $by, $what);
            }
        }
    }

    /**
     * A sale or a credit note, through the sales' screens: the document, its validation (its number), its entry.
     *
     * @param array<string, string> $refs
     */
    private function sale(Dossier $template, BuildOperation $operation, User $by, array $refs): string
    {
        $facts = $operation->facts;
        $credit = BuildOperationKind::SaleCredit === $operation->kind;
        $what = ($credit ? 'L’avoir de vente' : 'La vente').(null === $operation->ref ? '' : ' '.$operation->ref).' du '.FrenchFormat::date($operation->date);
        $type = $credit ? SalesDocumentType::CreditNote : SalesDocumentType::Invoice;
        if ($credit) {
            $credited = $facts->text('credits');
            $number = $refs[$credited] ?? $credited;
            $source = $this->salesDocuments->findOneBy(['dossier' => $template, 'type' => SalesDocumentType::Invoice, 'number' => $number])
                ?? throw DossierBuildInstallFailed::door($what, [\sprintf('la vente %s n’est pas dans le modèle.', $credited)]);
            $refusal = $this->sales->transformRefusal($source, SalesDocumentType::CreditNote);
            if (null !== $refusal) {
                throw DossierBuildInstallFailed::door($what, [$refusal]);
            }
            $document = $this->sales->transform($source, SalesDocumentType::CreditNote, $by);
            $draft = SalesDocumentDraft::of($document);
        } else {
            $document = null;
            $draft = new SalesDocumentDraft();
            $draft->customer = $facts->text('customer');
            $draft->reference = $facts->optionalText('reference') ?? '';
        }
        $draft->date = $operation->date->format('Y-m-d');
        $draft->lines = [];
        foreach ($facts->records('lines') as $line) {
            $draft->lines[] = $this->saleLine($template, $line, $what);
        }
        $fields = $this->sales->check($draft, $template, $type) ?? throw DossierBuildInstallFailed::door($what, $draft->errors);
        if (null === $document) {
            $document = $this->sales->create($template, $type, $fields, $by);
        } else {
            $this->sales->update($document, $fields, $by);
        }
        $this->entityManager->flush();

        $refusals = $this->sales->validationRefusals($document);
        if ([] !== $refusals) {
            throw DossierBuildInstallFailed::door($what, $refusals);
        }
        try {
            $this->sales->validate($document, $by);
        } catch (SalesRefused $refused) {
            throw DossierBuildInstallFailed::door($what, [$refused->getMessage()]);
        }
        $this->entityManager->flush();
        if (null === $document->getEntry()) {
            $check = $this->salesPosting->post($document, $by);
            if (!$check->posted) {
                throw DossierBuildInstallFailed::door($what, [] === $check->errors ? ['son écriture n’a pas pu être passée.'] : $check->errors);
            }
        }
        $number = $document->getNumber() ?? throw new \LogicException('A validated document is numbered.');

        foreach ($facts->records('lines') as $line) {
            $this->stock($template, $credit ? StockMovementKind::Adjustment : StockMovementKind::Exit, $line->text('article'), $operation->date, (string) $line->decimal('quantity'), null, \sprintf('%s %s', $type->label(), $number), $by, $what);
        }

        return $number;
    }

    /** @return array{article: string, designation: string, unit: string, quantity: string, unitPrice: string, discount: string, rate: string, source: string} */
    private function saleLine(Dossier $template, BuildRecord $line, string $what): array
    {
        $code = $line->text('article');
        $article = $this->articles->findOneByCode($template, $code) ?? throw DossierBuildInstallFailed::door($what, [\sprintf('l’article %s n’est pas dans le modèle.', $code)]);
        $price = $line->optionalMoney('price') ?? $article->getSalePrice() ?? throw DossierBuildInstallFailed::door($what, [\sprintf('l’article %s n’a pas de prix de vente.', $code)]);
        $rate = null === $line->optionalDecimal('rate') ? $article->getVatRate() : (string) $line->decimal('rate');
        $discount = $line->optionalDecimal('discount');

        return [
            'article' => $code,
            'designation' => $article->getDesignation(),
            'unit' => $article->getUnit(),
            'quantity' => str_replace('.', ',', (string) $line->decimal('quantity')->strippedOfTrailingZeros()),
            'unitPrice' => FrenchFormat::amount($price),
            'discount' => null === $discount ? '' : str_replace('.', ',', (string) $discount->strippedOfTrailingZeros()),
            'rate' => str_replace('.', ',', $rate ?? ''),
            'source' => '',
        ];
    }

    /** @param array<string, string> $refs */
    private function settlement(Dossier $template, BuildOperation $operation, BuildPreview $preview, string $at, User $by, array $refs): void
    {
        $facts = $operation->facts;
        $names = $facts->texts('invoices');
        $code = $facts->text('third_party');
        $what = \sprintf('Le règlement de %s (%s)', $code, implode(', ', $names));
        $party = $this->thirdParties->findOneByCode($template, $code) ?? throw DossierBuildInstallFailed::door($what, [\sprintf('le tiers %s n’est pas dans le modèle.', $code)]);
        $receipt = ThirdPartyKind::Customer === $party->getKind();
        $direction = $receipt ? PaymentDirection::Receipt : PaymentDirection::Disbursement;
        $number = $refs[$names[0]] ?? $names[0];

        $imputed = $preview->amountsAt($at, 'imputed');
        if ([] !== $imputed) {
            $lines = [];
            $total = Money::zero();
            foreach ($imputed as $row) {
                $total = $total->plus($row['amount']);
                $lines = [...$lines, ...$this->reduction($template, (string) $row['account'], $code, $row['amount'], $row['rate'], $receipt, $by)];
            }
            $lines[] = self::line($this->collective($party, $what), $code, $total, !$receipt);
            $journal = $this->generalJournal($template, $what);
            $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $number, mb_substr('Imputation des acomptes '.$party->getName().' '.$number, 0, 200), $lines), $number, $by, $what);
        }

        $amount = $preview->settlementAt($at);
        if (null !== $amount) {
            $this->payment($template, $operation, $party, $direction, $amount, $refs, $what, $by);
        }

        foreach ($preview->amountsAt($at, 'discount') as $row) {
            $account = $receipt ? '665000' : '765000';
            $lines = [...$this->reduction($template, $account, '', $row['amount'], $row['rate'], $receipt, $by), self::line($this->collective($party, $what), $code, $row['amount'], !$receipt)];
            $journal = $this->journals->findByType($template, $receipt ? JournalType::Sales : JournalType::Purchases)[0] ?? throw DossierBuildInstallFailed::door($what, ['le modèle n’a pas de journal des ventes ou des achats.']);
            $document = mb_substr('ESC-'.$number, 0, 40);
            $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $document, mb_substr('Escompte '.$party->getName().' '.$number, 0, 200), $lines), $document, $by, $what);
        }
    }

    /** @param array<string, string> $refs */
    /** @param array<string, string> $refs */
    private function payment(Dossier $template, BuildOperation $operation, ThirdParty $party, PaymentDirection $direction, Money $amount, array $refs, string $what, User $by): void
    {
        $facts = $operation->facts;
        $names = $facts->texts('invoices');
        $code = $party->getCode();
        $method = PaymentMethod::from($facts->text('method'));
        $chosen = $this->openInvoices($party, $direction, $names, $refs, $what);
        $dueOn = null;
        if (PaymentMethod::Bill === $method) {
            // A bill falls due with the invoices it settles, never before the day it is drawn.
            $dueOn = max([$operation->date, ...array_map(static fn (OpenInvoice $invoice): \DateTimeImmutable => $invoice->dueOn, $chosen)]);
        }
        $journal = $this->paymentJournal($template, $method, $facts->text('bank'), $what);
        $reference = self::paymentReference($method, $names[0]);
        try {
            $this->payments->record($template, new PaymentRequest($direction, $method, $code, $journal->getCode(), $operation->date, $reference, $amount, $dueOn, array_map(static fn (OpenInvoice $invoice): int => (int) $invoice->entry->getId(), $chosen)), $by);
        } catch (BankingRefused $refused) {
            throw DossierBuildInstallFailed::door($what, [] === $refused->errors ? [$refused->getMessage()] : $refused->errors);
        }
    }

    /**
     * The open invoices a settlement names, in its order: a sale by its `ref` (its number), a purchase or a sale by its
     * number, an open invoice of the opening by its number - a line of the à-nouveaux labelled « {number} du {date} ».
     * Two names may designate one entry: an opening names several invoices of a third party.
     *
     * @param list<string>          $names
     * @param array<string, string> $refs
     *
     * @return list<OpenInvoice>
     */
    private function openInvoices(ThirdParty $party, PaymentDirection $direction, array $names, array $refs, string $what): array
    {
        $open = $this->payments->openInvoices($party, $direction);
        $chosen = [];
        foreach ($names as $name) {
            $number = $refs[$name] ?? $name;
            $found = null;
            foreach ($open as $invoice) {
                if ($invoice->entry->getDocument() === $number) {
                    $found = $invoice;
                    break;
                }
            }
            foreach (null === $found ? $open : [] as $invoice) {
                foreach ($invoice->entry->getLines() as $line) {
                    if ($line->getThirdParty()?->getId() === $party->getId() && str_starts_with($line->getLabel(), $name.' du ')) {
                        $found = $invoice;
                        break 2;
                    }
                }
            }
            if (null === $found) {
                throw DossierBuildInstallFailed::door($what, [\sprintf('la facture %s n’est pas à régler.', $name)]);
            }
            $chosen[(int) $found->entry->getId()] = $found;
        }

        return array_values($chosen);
    }

    /** The journal of that bank or till for that method; the general journal a bill is drawn in. */
    private function paymentJournal(Dossier $template, PaymentMethod $method, string $bank, string $what): Journal
    {
        foreach ($this->payments->journalsFor($template, $method) as $journal) {
            if (PaymentMethod::Bill === $method || $journal->getCounterpartAccount()?->getNumber() === $bank) {
                return $journal;
            }
        }

        throw DossierBuildInstallFailed::door($what, [\sprintf('aucun journal de %s ne tient le compte %s.', mb_strtolower($method->label()), $bank)]);
    }

    /** @param array<string, int> $documents how many times each document reference was given in this chunk */
    private function bank(Dossier $template, BuildOperation $operation, User $by, array &$documents): void
    {
        $facts = $operation->facts;
        if ($facts->has('booked') && !$facts->bool('booked')) {
            return; // On the statement alone (step 10.8): the student enters it.
        }
        $what = \sprintf('La ligne de banque « %s » du %s', $facts->text('label'), FrenchFormat::date($operation->date));
        $bank = $facts->text('bank');
        $journal = $this->treasuryJournal($template, $bank, $what);
        $label = mb_substr($facts->text('label'), 0, 60);
        $rate = $facts->optionalDecimal('rate');
        $document = self::document($journal->getCode().'-'.$operation->date->format('ymd'), $documents);
        $lines = BankLineEntry::lines($facts->money('amount'), $bank, $facts->text('account'), '', null === $rate ? null : (string) $rate, $label);
        $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $document, $label, $lines), $document, $by, $what);
    }

    /** @param array<string, int> $documents */
    private function transfer(Dossier $template, BuildOperation $operation, User $by, array &$documents): void
    {
        $facts = $operation->facts;
        $from = $facts->text('from');
        $to = $facts->text('to');
        $amount = $facts->money('amount');
        $what = \sprintf('Le virement de %s à %s du %s', $from, $to, FrenchFormat::date($operation->date));
        $label = \sprintf('Virement interne de %s à %s', $from, $to);
        $document = self::document('VI-'.$operation->date->format('ymd'), $documents);
        $out = $this->treasuryJournal($template, $from, $what);
        $in = $this->treasuryJournal($template, $to, $what);
        $this->ensureAccount($template, self::TRANSFERS, $by);
        $this->record($template, AccountingModule::Banking, new EntryDraft($out->getCode(), $operation->date, $document, $label, [
            EntryLineDraft::debit(self::TRANSFERS, $amount, $label),
            EntryLineDraft::credit($from, $amount, $label),
        ]), $document, $by, $what);
        $this->record($template, AccountingModule::Banking, new EntryDraft($in->getCode(), $operation->date, $document, $label, [
            EntryLineDraft::debit($to, $amount, $label),
            EntryLineDraft::credit(self::TRANSFERS, $amount, $label),
        ]), $document, $by, $what);
    }

    private function entry(Dossier $template, BuildOperation $operation, User $by): void
    {
        $facts = $operation->facts;
        $lines = [];
        foreach ($facts->records('lines') as $line) {
            $lines[] = new EntryLineDraft(
                $line->text('account'),
                $line->optionalText('third_party') ?? '',
                $line->optionalText('label') ?? '',
                $line->optionalMoney('debit') ?? Money::zero(),
                $line->optionalMoney('credit') ?? Money::zero(),
            );
        }
        $draft = new EntryDraft($facts->text('journal'), $operation->date, $facts->text('document'), $facts->text('label'), $lines);
        try {
            $this->ledger->draft($template, $draft, $by);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door('L’écriture '.$facts->text('document'), $refused->errors);
        }
    }

    /** A fixed asset bought: its invoice as a purchase's, the fiche at its printed HT and VAT, its acquisition entry. */
    private function asset(Dossier $template, BuildOperation $operation, User $by): void
    {
        $facts = $operation->facts;
        $what = self::purchaseName($operation);
        $printed = $this->prepare($template, $operation)->printed;
        $raw = $facts->record('asset')->raw() + [
            'acquired_on' => $operation->date->format('Y-m-d'),
            'price' => (string) $printed->totalExcludingTax->toDecimal(),
            'vat' => (string) $printed->totalVat->toDecimal(),
            'supplier' => $facts->text('supplier'),
            'document' => $facts->text('number'),
        ];
        $draft = DemoFixedAssetFile::fromArray(['fixed_assets' => [$raw]], 'operations')->drafts[0];
        if ('' === trim($draft->depreciationAccount) && 'none' !== $draft->method) {
            // `depreciation_account` is optional in the format: the fiche's proposal, as the validator played it.
            $draft->depreciationAccount = FixedAssetRules::proposedDepreciationAccount(AccountNumber::normalize($draft->account), fn (string $number): ?Account => $this->accounts->findOneByNumber($template, $number)) ?? '';
        }
        $values = $this->fixedAssetSheet->check($draft, $template) ?? throw DossierBuildInstallFailed::door('L’immobilisation '.$draft->code, $draft->errors);
        $asset = $this->fixedAssetSheet->create($template, $values, $by);
        $this->entityManager->flush();
        if ([] === $this->fixedAssetPostings->standing($template, $this->fixedAssetPostings->acquisitionDocument($asset))) {
            $check = $this->fixedAssetPostings->postAcquisition($template, $asset, $by);
            if (!$check->posted) {
                throw DossierBuildInstallFailed::door($what, [] === $check->errors ? ['son écriture n’a pas pu être passée.'] : $check->errors);
            }
        }
    }

    /**
     * A day's takings: one entry in the treasury the validator chose (a till, or a bank for a card), each taking split
     * into its revenue and its VAT by BankLineEntry, the treasury debited of their total.
     *
     * @param array<string, int> $documents
     */
    private function cashSales(Dossier $template, BuildOperation $operation, BuildPreview $preview, string $at, User $by, array &$documents): void
    {
        $facts = $operation->facts;
        $what = \sprintf('Les recettes du %s', FrenchFormat::date($operation->date));
        $treasury = $preview->amountsAt($at, 'takings')[0] ?? throw new \LogicException('The validator chooses the treasury of the takings.');
        $account = (string) $treasury['account'];
        $journal = $this->treasuryJournal($template, $account, $what);
        $label = 'card' === $facts->text('method') ? 'Recettes du jour par carte' : 'Recettes du jour (ticket Z)';
        $lines = [];
        foreach ($facts->records('takings') as $taking) {
            foreach (BankLineEntry::lines($taking->money('amount'), $account, $facts->text('account'), '', (string) $taking->decimal('rate'), $label) as $line) {
                if ($line->account !== $account) {
                    $lines[] = $line;
                }
            }
        }
        $lines[] = EntryLineDraft::debit($account, $treasury['amount'], $label);
        $document = self::document('Z-'.$operation->date->format('ymd'), $documents);
        $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $document, $label, $lines), $document, $by, $what);
    }

    /**
     * An advance received (419100) or paid (409100), its third party on the line, its VAT at the validator's rate.
     *
     * @param array<string, int> $documents
     */
    private function advance(Dossier $template, BuildOperation $operation, BuildPreview $preview, string $at, User $by, array &$documents): void
    {
        $facts = $operation->facts;
        $code = $facts->text('third_party');
        $what = \sprintf('L’acompte de %s du %s', $code, FrenchFormat::date($operation->date));
        $party = $this->thirdParties->findOneByCode($template, $code) ?? throw DossierBuildInstallFailed::door($what, [\sprintf('le tiers %s n’est pas dans le modèle.', $code)]);
        $row = $preview->amountsAt($at, 'advance')[0] ?? throw new \LogicException('The validator computes every advance.');
        $account = (string) $row['account'];
        $this->ensureAccount($template, $account, $by);
        $bank = $facts->text('bank');
        $journal = $this->treasuryJournal($template, $bank, $what);
        $label = mb_substr('Acompte '.$party->getName(), 0, 60);
        $received = ThirdPartyKind::Customer === $party->getKind();
        $document = self::document($journal->getCode().'-'.$operation->date->format('ymd'), $documents);
        $lines = BankLineEntry::lines($received ? $row['amount'] : $row['amount']->negated(), $bank, $account, $code, $row['rate'], $label);
        $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $document, $label, $lines), $document, $by, $what);
    }

    /** A fixed asset sold: its way out as the fiche records it (FixedAssetDisposals), then its entry. */
    private function disposal(Dossier $template, BuildOperation $operation, User $by): void
    {
        $facts = $operation->facts;
        $code = $facts->text('asset');
        $what = \sprintf('La cession de %s', $code);
        $asset = $this->fixedAssets->findOneByCode($template, $code) ?? throw DossierBuildInstallFailed::door($what, [\sprintf('l’immobilisation %s n’est pas dans le modèle.', $code)]);
        $draft = new DisposalDraft();
        $draft->kind = DisposalKind::Sale->value;
        $draft->disposedOn = $operation->date->format('Y-m-d');
        $draft->price = $facts->money('price')->cents;
        $draft->buyer = $facts->optionalText('buyer') ?? '';
        $values = $this->fixedAssetDisposals->check($draft, $template, $asset) ?? throw DossierBuildInstallFailed::door($what, $draft->errors);
        $this->fixedAssetDisposals->record($template, $asset, $values, $by);
        $this->entityManager->flush();
        if (!$this->fixedAssetDisposals->isPosted($template, $asset)) {
            $check = $this->fixedAssetPostings->postDisposal($template, $asset, $by);
            if (!$check->posted) {
                throw DossierBuildInstallFailed::door($what, [] === $check->errors ? ['son écriture n’a pas pu être passée.'] : $check->errors);
            }
        }
    }

    /** A loan released on the operation's day: the bank against the loan's account; its installments are the assembly's. */
    private function loan(Dossier $template, BuildOperation $operation, User $by): void
    {
        $facts = $operation->facts;
        $code = $facts->text('code');
        $what = 'L’emprunt '.$code;
        $bank = $facts->text('bank');
        $journal = $this->treasuryJournal($template, $bank, $what);
        $label = mb_substr('Déblocage '.$facts->text('label'), 0, 60);
        $document = mb_substr('EMP-'.$code, 0, 40);
        $capital = $facts->money('capital');
        $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $document, $label, [
            EntryLineDraft::debit($bank, $capital, $label),
            EntryLineDraft::credit($facts->optionalText('account') ?? '164000', $capital, $label),
        ]), $document, $by, $what);
    }

    /**
     * A capital subscribed and paid up, by the standard templates: CAPSOUS for the amount subscribed, CAPLIBN in the
     * bank's journal and CAPVERS for the part paid up.
     *
     * @param array<string, int> $documents
     */
    private function capital(Dossier $template, BuildOperation $operation, User $by, array &$documents): void
    {
        $facts = $operation->facts;
        $what = \sprintf('Le capital souscrit le %s', FrenchFormat::date($operation->date));
        $amount = $facts->money('amount');
        $paid = $facts->optionalMoney('paid_up') ?? $amount;
        $document = self::document('CAP-'.$operation->date->format('ymd'), $documents);
        [$journal, $label, $lines] = $this->templateLines($template, 'CAPSOUS', $operation->date, $amount, [], $what);
        $this->ledgerDraft($template, new EntryDraft($journal, $operation->date, $document, $label, $lines), $by, $what);
        if (!$paid->isPositive()) {
            return;
        }
        $bank = $facts->text('bank');
        [, $label, $lines] = $this->templateLines($template, 'CAPLIBN', $operation->date, $paid, [], $what);
        $lines[] = EntryLineDraft::debit($bank, $paid, $label);
        $this->ledgerDraft($template, new EntryDraft($this->treasuryJournal($template, $bank, $what)->getCode(), $operation->date, $document, $label, $lines), $by, $what);
        [$journal, $label, $lines] = $this->templateLines($template, 'CAPVERS', $operation->date, $paid, [], $what);
        $this->ledgerDraft($template, new EntryDraft($journal, $operation->date, $document, $label, $lines), $by, $what);
    }

    /** The allocation of the result voted by the meeting: AFFRES for a profit, its parts as the validator computed them; AFFPERTE for a loss. */
    private function allocation(Dossier $template, BuildOperation $operation, BuildPreview $preview, string $at, User $by): void
    {
        $what = \sprintf('L’affectation du résultat du %s', FrenchFormat::date($operation->date));
        $result = $preview->amountsAt($at, 'result')[0]['amount'] ?? throw new \LogicException('The validator computes the allocation.');
        $typed = [];
        foreach ([...$preview->amountsAt($at, 'part'), ...$preview->amountsAt($at, 'retained_earnings')] as $row) {
            $typed[(string) $row['account']] = $row['amount'];
        }
        $document = 'AGO-'.$operation->date->format('Y-m-d');
        if ($result->isNegative()) {
            [$journal, $label, $lines] = $this->templateLines($template, 'AFFPERTE', $operation->date, $result->negated(), [], $what);
        } else {
            [$journal, $label, $lines] = $this->templateLines($template, 'AFFRES', $operation->date, $result, $typed, $what);
        }
        $this->ledgerDraft($template, new EntryDraft($journal, $operation->date, $document, $label.' (assemblée du '.$operation->date->format('d/m/Y').')', $lines), $by, $what);
    }

    /**
     * A bad debt: what the validator says is left due, its VAT given back at the invoice's rate, the loss on 654000,
     * against the receivable's collective.
     *
     * @param array<string, string> $refs
     */
    private function badDebt(Dossier $template, BuildOperation $operation, BuildPreview $preview, string $at, User $by, array $refs): void
    {
        $name = $operation->facts->text('invoice');
        $what = \sprintf('La créance irrécouvrable %s', $name);
        $row = $preview->amountsAt($at, 'written_off')[0] ?? throw new \LogicException('The validator computes every bad debt.');
        [$party, $account] = $this->receivable($template, $refs[$name] ?? $name, $name, $what);
        $lines = [...$this->reduction($template, '654000', '', $row['amount'], $row['rate'], true, $by), self::line($account, $party->getCode(), $row['amount'], false)];
        $journal = $this->generalJournal($template, $what);
        $document = mb_substr('IRR-'.($refs[$name] ?? $name), 0, 40);
        $this->record($template, AccountingModule::Banking, new EntryDraft($journal->getCode(), $operation->date, $document, mb_substr('Créance irrécouvrable '.$party->getName().' '.($refs[$name] ?? $name), 0, 200), $lines), $document, $by, $what);
    }

    /** A tax notice: the tax against 447000 on its day, then its payment from the bank on its due date. */
    private function taxNotice(Dossier $template, BuildOperation $operation, User $by): void
    {
        $facts = $operation->facts;
        $tax = $facts->text('tax');
        $what = \sprintf('L’avis « %s »', $facts->text('label'));
        $account = self::TAX_ACCOUNTS[$tax] ?? throw new \LogicException('The format knows three taxes.');
        $this->ensureAccount($template, $account, $by);
        $this->ensureAccount($template, '447000', $by);
        $amount = $facts->money('amount');
        $label = mb_substr($facts->text('label'), 0, 60);
        $document = self::TAX_DOCUMENTS[$tax].'-'.$operation->date->format('Y');
        $this->record($template, AccountingModule::Tax, new EntryDraft($this->generalJournal($template, $what)->getCode(), $operation->date, $document, $label, [
            EntryLineDraft::debit($account, $amount, $label),
            EntryLineDraft::credit('447000', $amount, $label),
        ]), $document, $by, $what);
        $bank = $facts->text('bank');
        $this->record($template, AccountingModule::Tax, new EntryDraft($this->treasuryJournal($template, $bank, $what)->getCode(), $facts->date('due'), $document, $label, [
            EntryLineDraft::debit('447000', $amount, $label),
            EntryLineDraft::credit($bank, $amount, $label),
        ]), $document, $by, $what);
    }

    /** A physical inventory of the main storage place, counted as given and validated: StockCounts writes the gaps. */
    private function stockCount(Dossier $template, BuildOperation $operation, User $by): void
    {
        $what = \sprintf('L’inventaire du %s', FrenchFormat::date($operation->date));
        $counted = [];
        foreach ($operation->facts->records('counts') as $count) {
            $counted[$count->text('article')] = $count->decimal('quantity');
        }
        $count = $this->stockCounts->open($template, $operation->date, StockMovement::MAIN_LOCATION, $by);
        $lines = [];
        foreach ($count->getLines() as $line) {
            $quantity = $counted[$line->article] ?? null;
            $lines[] = new StockCountLine($line->article, $quantity, null === $quantity ? '' : 'Inventaire physique du '.FrenchFormat::date($operation->date));
        }
        $this->stockCounts->save($count, $lines, $by);
        try {
            $this->stockCounts->validate($count, Assistance::at($this->assistanceLevels->for($template)), $by);
        } catch (StockCountRefused $refused) {
            throw DossierBuildInstallFailed::door($what, $refused->reasons);
        }
    }

    /**
     * What reduces what a third party owes or is owed, against its collective: the amount excluding tax on `$account`,
     * its VAT given back on the VAT collected (a customer) or deducted (a supplier), split at the rate by BankLineEntry.
     *
     * @return list<EntryLineDraft>
     */
    private function reduction(Dossier $template, string $account, string $thirdParty, Money $amount, ?string $rate, bool $customer, User $by): array
    {
        $this->ensureAccount($template, $account, $by);
        $vat = BankLineEntry::vatIn($amount, $rate);
        $lines = [self::line($account, $thirdParty, $amount->minus($vat), $customer)];
        if (!$vat->isZero()) {
            $lines[] = self::line($customer ? BankLineEntry::COLLECTED_VAT : BankLineEntry::DEDUCTIBLE_VAT, '', $vat, $customer);
        }

        return $lines;
    }

    /**
     * The customer and the collective account of an open receivable: a sale of the construction by its number, an open
     * invoice of the opening by its number (a line of the à-nouveaux labelled « {number} du {date} »).
     *
     * @return array{0: ThirdParty, 1: string}
     */
    private function receivable(Dossier $template, string $number, string $name, string $what): array
    {
        foreach ($this->payments->openInvoicesOf($template, PaymentDirection::Receipt) as $partyId => $invoices) {
            foreach ($invoices as $invoice) {
                foreach ($invoice->entry->getLines() as $line) {
                    $party = $line->getThirdParty();
                    if (null !== $party && $party->getId() === $partyId && ($invoice->entry->getDocument() === $number || str_starts_with($line->getLabel(), $name.' du '))) {
                        return [$party, $line->getAccount()->getNumber()];
                    }
                }
            }
        }

        throw DossierBuildInstallFailed::door($what, [\sprintf('la facture %s n’est pas à régler.', $name)]);
    }

    private function collective(ThirdParty $party, string $what): string
    {
        return $party->getAccount()?->getNumber() ?? throw DossierBuildInstallFailed::door($what, [\sprintf('le tiers %s n’est tenu sur aucun compte.', $party->getCode())]);
    }

    /**
     * A standard template called as F6 calls it (TemplateCall): its amount, its typed lines filled by account; the lines
     * with nothing on them left out.
     *
     * @param array<string, Money> $typed signed: a negative amount goes to the other side
     *
     * @return array{0: string, 1: string, 2: list<EntryLineDraft>} its journal, its label and its lines
     */
    private function templateLines(Dossier $template, string $code, \DateTimeImmutable $date, Money $amount, array $typed, string $what): array
    {
        $called = $this->entryTemplates->findOneByCode($template, $code) ?? throw DossierBuildInstallFailed::door($what, [\sprintf('le modèle d’écriture %s n’est pas dans le dossier.', $code)]);
        $lines = TemplateCall::lines($called, $date, $amount, '', '', fn (string $number): ?Account => $this->accounts->findOneByNumber($template, $number));
        if ([] !== $lines['errors']) {
            throw DossierBuildInstallFailed::door($what, array_values($lines['errors']));
        }
        $drafts = [];
        foreach ($lines['lines'] as $line) {
            $given = $typed[$line->account] ?? null;
            if (null !== $given) {
                $drafts[] = self::line($line->account, $line->thirdParty, $given, 0 !== $line->debit);
            } elseif (0 !== $line->debit || 0 !== $line->credit) {
                $drafts[] = new EntryLineDraft($line->account, $line->thirdParty, $line->label, Money::cents($line->debit), Money::cents($line->credit));
            }
        }

        return [$called->getJournal()->getCode(), $called->getLabel(), $drafts];
    }

    private function ledgerDraft(Dossier $template, EntryDraft $draft, User $by, string $what): void
    {
        try {
            $this->ledger->draft($template, $draft, $by);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door($what, $refused->errors);
        }
    }

    private function generalJournal(Dossier $template, string $what): Journal
    {
        return $this->journals->findByType($template, JournalType::General)[0] ?? throw DossierBuildInstallFailed::door($what, ['le modèle n’a pas de journal d’opérations diverses.']);
    }

    /** An account the natures write on, opened in the plan (AccountSheet) when the reference chart did not give it. */
    private function ensureAccount(Dossier $template, string $number, User $by): void
    {
        if (null !== $this->accounts->findOneByNumber($template, $number)) {
            return;
        }
        $draft = new AccountDraft();
        $draft->number = $number;
        $draft->label = self::ACCOUNTS[$number] ?? $number;
        $draft->lettrable = AccountNumber::isLettrableByDefault($number);
        $draft->collective = AccountNumber::isCollectiveByDefault($number);
        if (!$this->accountSheet->check($draft, $template)) {
            throw DossierBuildInstallFailed::door('Le compte '.$number, $draft->errors);
        }
        $this->accountSheet->create($template, $draft, $by);
        $this->entityManager->flush();
    }

    /** The bank or cash journal that keeps that account. */
    private function treasuryJournal(Dossier $template, string $account, string $what): Journal
    {
        foreach ([...$this->journals->findByType($template, JournalType::Bank), ...$this->journals->findByType($template, JournalType::Cash)] as $journal) {
            if ($journal->getCounterpartAccount()?->getNumber() === $account) {
                return $journal;
            }
        }

        throw DossierBuildInstallFailed::door($what, [\sprintf('aucun journal de banque ou de caisse ne tient le compte %s.', $account)]);
    }

    private function record(Dossier $template, AccountingModule $module, EntryDraft $draft, string $reference, User $by, string $what): void
    {
        try {
            $this->gateway->record($template, new EntryProposal($module, $draft, $reference), $by);
        } catch (EntryRefused $refused) {
            throw DossierBuildInstallFailed::door($what, $refused->errors);
        }
    }

    /** A movement of a tracked article (StockMovements); nothing for an article that follows no stock. */
    private function stock(Dossier $template, StockMovementKind $kind, string $code, \DateTimeImmutable $date, string $quantity, ?Money $unitCost, string $label, User $by, string $what): void
    {
        $article = $this->articles->findOneByCode($template, $code);
        if (null === $article || !$article->isStockTracked()) {
            return;
        }
        $draft = new StockMovementDraft();
        $draft->kind = $kind->value;
        $draft->article = $code;
        $draft->date = $date->format('Y-m-d');
        $draft->quantity = $quantity;
        $draft->unitCost = null === $unitCost ? '' : (string) $unitCost->toDecimal();
        $draft->label = $label;
        $fields = $this->stockMovements->check($draft, $template) ?? throw DossierBuildInstallFailed::door($what.' (stock de '.$code.')', $draft->errors);
        $this->stockMovements->record($template, $fields, $by);
    }

    /** @return array<array-key, array{designation: string, unit: string}> the articles a purchase names, by code */
    private function articleTexts(Dossier $template, BuildRecord $facts): array
    {
        $texts = [];
        foreach ($facts->records('lines') as $line) {
            $code = $line->optionalText('article');
            $article = null === $code ? null : $this->articles->findOneByCode($template, $code);
            if (null !== $article) {
                $texts[$article->getCode()] = ['designation' => $article->getDesignation(), 'unit' => $article->getUnit()];
            }
        }

        return $texts;
    }

    private static function purchaseName(BuildOperation $operation): string
    {
        return \sprintf('%s %s de %s', BuildOperationKind::PurchaseCredit === $operation->kind ? 'L’avoir' : 'La facture', $operation->facts->text('number'), $operation->facts->text('supplier'));
    }

    /** A line on the debit or the credit; a negative amount (a discount line) changes side. */
    private static function line(string $account, string $thirdParty, Money $amount, bool $debit, ?\DateTimeImmutable $due = null): EntryLineDraft
    {
        if ($amount->isNegative()) {
            $debit = !$debit;
            $amount = $amount->abs();
        }

        return $debit ? EntryLineDraft::debit($account, $amount, '', $thirdParty, $due) : EntryLineDraft::credit($account, $amount, '', $thirdParty, $due);
    }

    /** The reference a settlement carries: its method's prefix and the first invoice it settles, 40 characters at most. */
    public static function paymentReference(PaymentMethod $method, string $invoice): string
    {
        $prefix = match ($method) {
            PaymentMethod::Transfer => 'VIR',
            PaymentMethod::Cheque => 'CHQ',
            PaymentMethod::Card => 'CB',
            PaymentMethod::DirectDebit => 'PRLV',
            PaymentMethod::Cash => 'ESP',
            PaymentMethod::Bill => 'LCR',
        };

        return mb_substr($prefix.'-'.$invoice, 0, 40);
    }

    /** @param array<string, int> $documents */
    private static function document(string $base, array &$documents): string
    {
        $documents[$base] = ($documents[$base] ?? 0) + 1;

        return 1 === $documents[$base] ? $base : $base.'-'.$documents[$base];
    }
}
