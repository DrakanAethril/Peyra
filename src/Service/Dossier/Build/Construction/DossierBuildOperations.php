<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountingModule;
use App\Enum\Accounting\JournalType;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Inventory\StockMovementKind;
use App\Enum\Sales\SalesDocumentType;
use App\Enum\ThirdParty\PaymentMethod;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Inventory\ArticleRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Chart\AccountDraft;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Chart\AccountSheet;
use App\Service\Accounting\Gateway\AccountingGateway;
use App\Service\Accounting\Gateway\EntryProposal;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\Ledger;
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
use App\Service\Inventory\Stock\StockMovementDraft;
use App\Service\Inventory\Stock\StockMovements;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Sales\SalesPosting;
use App\Service\Sales\SalesRefused;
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
 * - `transfer`: two entries through 580000, one in each journal - the account opened in the plan (AccountSheet) when the
 *   reference chart, which stops at 58, did not give it.
 * - `entry`: the Ledger, as typed.
 *
 * The other natures come with step 10.7b.
 */
final readonly class DossierBuildOperations
{
    /** Internal transfers (« virements internes »). */
    public const string TRANSFERS = '580000';
    /** TVA due intracommunautaire: the VAT a buyer self-assesses (VatEntryReading reads 4452). */
    public const string SELF_ASSESSED_VAT = '445200';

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
                default:
                    throw new \LogicException(\sprintf('An operation « %s » is not installed yet (step 10.7b).', $operation->kind->value));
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

    /** The entry a purchase of the construction wrote: its number, in a purchases journal, on its supplier. */
    public function purchaseEntryOf(Dossier $template, BuildOperation $operation): ?Entry
    {
        $supplier = $operation->facts->text('supplier');
        foreach ($this->entries->findByDocumentReference($template, $operation->facts->text('number')) as $entry) {
            if (JournalType::Purchases !== $entry->getJournal()->getType()) {
                continue;
            }
            foreach ($entry->getLines() as $line) {
                if ($line->getThirdParty()?->getCode() === $supplier) {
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
        if (null !== $facts->optionalDecimal('discount')) {
            throw new \LogicException('A cash discount is not installed yet (step 10.7b).');
        }
        $names = $facts->texts('invoices');
        $code = $facts->text('third_party');
        $what = \sprintf('Le règlement de %s (%s)', $code, implode(', ', $names));
        $party = $this->thirdParties->findOneByCode($template, $code) ?? throw DossierBuildInstallFailed::door($what, [\sprintf('le tiers %s n’est pas dans le modèle.', $code)]);
        $direction = ThirdPartyKind::Customer === $party->getKind() ? PaymentDirection::Receipt : PaymentDirection::Disbursement;
        $method = PaymentMethod::from($facts->text('method'));
        $amount = $preview->settlementAt($at) ?? throw new \LogicException('The validator computes every settlement.');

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
        if (null === $this->accounts->findOneByNumber($template, self::TRANSFERS)) {
            $draft = new AccountDraft();
            $draft->number = self::TRANSFERS;
            $draft->label = 'Virements internes';
            $draft->lettrable = AccountNumber::isLettrableByDefault(self::TRANSFERS);
            $draft->collective = AccountNumber::isCollectiveByDefault(self::TRANSFERS);
            if (!$this->accountSheet->check($draft, $template)) {
                throw DossierBuildInstallFailed::door('Le compte '.self::TRANSFERS, $draft->errors);
            }
            $this->accountSheet->create($template, $draft, $by);
            $this->entityManager->flush();
        }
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
