<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\EntryTemplate;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Accounting\SubscriptionTarget;
use App\Enum\Document\DocumentType;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Inventory\StockMovementKind;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Ledger\EntryRules;
use App\Service\Accounting\Subscription\SubscriptionDraft;
use App\Service\Accounting\Subscription\SubscriptionRules;
use App\Service\Assets\FixedAssetDraft;
use App\Service\Assets\FixedAssetRules;
use App\Service\Assets\FixedAssetValues;
use App\Service\Document\Generator\InvoiceOperation;
use App\Service\Document\Generator\InvoiceOrder;
use App\Service\Document\Generator\InvoiceRules;
use App\Service\Document\Processing\PieceParty;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Inventory\ArticleDraft;
use App\Service\Inventory\ArticleFields;
use App\Service\Inventory\ArticleRules;
use App\Service\Inventory\Stock\StockMovementDraft;
use App\Service\Inventory\Stock\StockMovementRules;
use App\Service\ThirdParty\ThirdPartyDraft;
use App\Service\ThirdParty\ThirdPartyRules;
use App\Service\ThirdParty\ThirdPartySheet;

/**
 * The doors of the screens played at blank (conception § 17.4.2, family 5), as FecImportRehearsal plays them for a FEC:
 * the dossier the chunks would make is built in memory - never persisted - and each third party, article, fixed asset,
 * subscription and purchase goes through ThirdPartyRules, ArticleRules, FixedAssetRules, SubscriptionRules or
 * InvoiceRules. A door's first error becomes the chunk's refusal (`door.*`), at the path of the field it names.
 */
final class BuildRehearsal
{
    /** Draft fields named otherwise in the document. */
    private const array FIELDS = [
        'auxiliaryCode' => 'auxiliary', 'vatNumber' => 'vat', 'contactName' => 'contact', 'paymentMethod' => 'method',
        'termKind' => 'terms.kind', 'termDays' => 'terms.days', 'termDay' => 'terms.day',
        'salePrice' => 'price', 'vatRate' => 'rate', 'revenueAccount' => 'account', 'stockTracked' => 'stock', 'valuationMethod' => 'method', 'minimumStock' => 'minimum',
        'firstMonth' => 'first_month', 'thirdParty' => 'supplier',
        'dueDate' => 'due', 'orderReference' => 'order', 'unitCost' => 'unit_cost',
    ];

    private Dossier $dossier;
    /** @var array<array-key, Account> by number */
    private array $accounts = [];
    /** @var array<array-key, ThirdParty> by code */
    private array $thirdParties = [];
    /** @var array<array-key, true> the auxiliary codes given */
    private array $auxiliaries = [];
    /** @var array<array-key, true> the articles' codes */
    private array $articles = [];
    /** @var list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}> */
    public readonly array $exercises;
    private EntryTemplate $subscriptionTemplate;

    /** @param array<array-key, true> $accounts the dossier's plan: its reference chart and `chart` */
    public function __construct(CompanyChunk $company, array $accounts)
    {
        $this->dossier = new Dossier(DossierKind::Template, $company->company->company, $company->company->dossierDate, null, null, $company->company->dossierDate, null);
        $labels = [];
        foreach ($company->chart->accounts as $account) {
            $labels[$account['number']] = $account['label'];
        }
        foreach (array_keys($accounts) as $number) {
            $number = (string) $number;
            $this->accounts[$number] = new Account($this->dossier, $number, $labels[$number] ?? $number, AccountNumber::isLettrableByDefault($number), AccountNumber::isCollectiveByDefault($number), AccountOrigin::Created);
        }
        $exercises = [];
        foreach ($company->company->exercises as $exercise) {
            $exercises[] = ['start' => $exercise['start'], 'end' => $exercise['end']];
        }
        usort($exercises, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $this->exercises = $exercises;
        $this->subscriptionTemplate = new EntryTemplate($this->dossier, 'ABO', 'Abonnement', new Journal($this->dossier, 'ACH', 'Achats', JournalType::Purchases, null));
    }

    public function account(string $number): ?Account
    {
        return $this->accounts[$number] ?? null;
    }

    public function thirdParty(string $code): ?ThirdParty
    {
        return $this->thirdParties[$code] ?? null;
    }

    /** The third party as ThirdPartyRules reads it, kept for the doors that name it. */
    public function addThirdParty(ThirdPartyDraft $draft, string $path): ThirdParty
    {
        $draft = self::withDefaultCollective($draft);
        $fields = ThirdPartyRules::check(
            $draft,
            $this->account(...),
            fn (string $code): ?string => isset($this->thirdParties[$code]) ? $this->thirdParties[$code]->getName() : null,
            fn (string $code): ?string => isset($this->auxiliaries[$code]) ? $code : null,
        );
        if (null === $fields) {
            throw self::refused(BuildRefusalCode::DoorThirdParty, $path, $draft->errors, 'Corrige ce tiers comme la fiche le demanderait (format_guide, `third_parties`).');
        }
        $thirdParty = new ThirdParty($this->dossier, $draft->code, $fields->kind, $draft->name);
        ThirdPartySheet::write($thirdParty, $draft, $fields);
        $this->thirdParties[$draft->code] = $thirdParty;
        if (null !== $fields->auxiliaryCode) {
            $this->auxiliaries[$fields->auxiliaryCode] = true;
        }

        return $thirdParty;
    }

    /**
     * A copy of the draft, the catalogue's default collective (411000, 401000) taken for a code auxiliaire given without
     * `account` - refused before, the model reading the default as already in place (recette 10.17). The rehearsal and
     * the installation both read it.
     */
    public static function withDefaultCollective(ThirdPartyDraft $draft): ThirdPartyDraft
    {
        $draft = clone $draft;
        if ('' === trim($draft->account) && '' !== trim($draft->auxiliaryCode)) {
            $draft->account = ThirdPartyKind::tryFrom($draft->kind)?->defaultAccountNumber() ?? '';
        }

        return $draft;
    }

    /** A third party of the dossier as a pièce's proposal names it (its account or auxiliary code, its name), null without an account. */
    public function partyOf(string $code): ?PieceParty
    {
        $thirdParty = $this->thirdParties[$code] ?? null;

        return null === $thirdParty ? null : PieceParty::of($thirdParty);
    }

    public function checkArticle(ArticleDraft $draft, string $path): ArticleFields
    {
        $draft = clone $draft;
        $fields = ArticleRules::check($draft, fn (string $code): bool => isset($this->articles[$code]), fn (string $number): ?int => isset($this->accounts[$number]) ? (int) $number[0] : null);
        if (null === $fields) {
            throw self::refused(BuildRefusalCode::DoorArticle, $path, $draft->errors, 'Corrige cet article comme la fiche le demanderait (format_guide, `articles`).');
        }
        $this->articles[$fields->code] = true;

        return $fields;
    }

    public function checkFixedAsset(FixedAssetDraft $draft, string $path): FixedAssetValues
    {
        $draft = clone $draft;
        if ('' === trim($draft->depreciationAccount) && 'none' !== $draft->method) {
            // `depreciation_account` is optional in the format: the fiche's proposal, as the screen offers it.
            $draft->depreciationAccount = FixedAssetRules::proposedDepreciationAccount(AccountNumber::normalize($draft->account), $this->account(...)) ?? '';
        }
        $values = FixedAssetRules::check($draft, $this->account(...), fn (string $code): ?ThirdParty => $this->thirdParties[$code] ?? null, static fn (string $code): ?string => null);

        return $values ?? throw self::refused(BuildRefusalCode::DoorFixedAsset, $path, $draft->errors, 'Corrige cette immobilisation comme la fiche le demanderait (format_guide, `fixed_assets`).');
    }

    /** A subscription of the opening, its template left to the installation: what the fiche says of the rest. */
    public function checkSubscription(BuildRecord $subscription, string $path): void
    {
        $draft = new SubscriptionDraft();
        $draft->label = $subscription->text('label');
        $draft->template = 'ABO';
        $draft->day = (string) $subscription->int('day');
        $draft->firstMonth = $subscription->date('first_month')->format('Y-m-01');
        $draft->occurrences = (string) $subscription->int('occurrences');
        $draft->pattern = $subscription->text('pattern');
        $draft->target = SubscriptionTarget::Pending->value;
        $template = $this->subscriptionTemplate;
        $exercises = $this->exercises;
        $fields = SubscriptionRules::check(
            $draft,
            static fn (string $code): ?EntryTemplate => 'ABO' === $code ? $template : null,
            static fn (EntryTemplate $template): bool => false,
            fn (string $code): ?ThirdParty => $this->thirdParties[$code] ?? null,
            static function (\DateTimeImmutable $month) use ($exercises): bool {
                foreach ($exercises as $exercise) {
                    if ($month >= $exercise['start']->modify('first day of this month') && $month <= $exercise['end']) {
                        return true;
                    }
                }

                return false;
            },
        );
        if (null === $fields) {
            throw self::refused(BuildRefusalCode::DoorSubscription, $path, $draft->errors, 'Corrige cet abonnement comme la fiche le demanderait (format_guide, `subscriptions`).');
        }
    }

    /**
     * A line of the opening stock, recorded as the stock movements' screen records an entry on the opening day.
     *
     * @param callable(string): ?bool $tracked whether the article of that code follows its stock, null when there is no such article
     */
    public function checkStockEntry(BuildRecord $line, \DateTimeImmutable $day, callable $tracked, string $path): void
    {
        $draft = self::stockEntry($line, $day);
        if (null === StockMovementRules::check($draft, $tracked, $this->dossier->getDossierDate())) {
            throw self::refused(BuildRefusalCode::DoorStock, $path, $draft->errors, 'Le stock d’ouverture ne porte que des articles suivis en stock (`stock: true`), à quantité et coût positifs.');
        }
    }

    /** The entry of an opening stock's line, as the installation records it (StockMovements). */
    public static function stockEntry(BuildRecord $line, \DateTimeImmutable $day): StockMovementDraft
    {
        $draft = new StockMovementDraft();
        $draft->kind = StockMovementKind::Entry->value;
        $draft->article = $line->text('article');
        $draft->date = $day->format('Y-m-d');
        $draft->quantity = (string) $line->decimal('quantity');
        $draft->unitCost = (string) $line->money('unit_cost')->toDecimal();
        $draft->label = 'Stock d’ouverture';

        return $draft;
    }

    /**
     * A line of the opening balance as the entry of the à-nouveaux would take it: a collective account names its third
     * party, a third party goes with its account (EntryRules::thirdPartyFault()).
     */
    public function checkOpeningLine(string $number, ?string $code, string $path): void
    {
        $account = $this->account($number);
        if (null === $account) {
            return;
        }
        $fault = EntryRules::thirdPartyFault($account, null === $code ? null : $this->thirdParty($code), null !== $code);
        if (null !== $fault) {
            throw new BuildFault(BuildRefusalCode::DoorOpening, $path, $fault, 'Nomme le tiers (`third_party`) d’une ligne sur un compte collectif ; un compte général ne prend que le tiers tenu sur lui ; le tiers d’une facture ouverte est tenu sur un compte (`account` de sa fiche).');
        }
    }

    /**
     * A purchase, a supplier's credit note or the purchase of a fixed asset as the generator of pièces reads it. A line
     * without a designation takes its article's.
     *
     * @param array<array-key, array{designation: string, unit: string}> $articles by code
     */
    public function checkInvoice(BuildRecord $operation, \DateTimeImmutable $date, bool $credit, array $articles, string $path): InvoiceOperation
    {
        $order = self::invoiceOrder($operation, $date, $credit, $articles);
        $isSupplier = fn (string $code): bool => ThirdPartyKind::Supplier === ($this->thirdParties[$code] ?? null)?->getKind();
        $invoice = InvoiceRules::check($order, $isSupplier);
        if (null === $invoice) {
            $errors = [];
            foreach ($order->errors as $field => $error) {
                $errors['orderReference' === $field && $credit ? 'credits' : (string) preg_replace('/^line\.(\d+)\./', 'lines.$1.', $field)] = $error;
            }
            throw self::refused(BuildRefusalCode::DoorInvoice, $path, $errors, 'Corrige la pièce comme le générateur de pièces le demanderait : fournisseur, numéro, date, lignes (désignation, quantité, prix, taux).');
        }

        return $invoice;
    }

    /**
     * The order the generator of pièces reads a purchase from - the validator's rehearsal and the installation
     * (DossierBuildOperations) alike. A line without a designation or a unit takes its article's.
     *
     * @param array<array-key, array{designation: string, unit: string}> $articles by code
     */
    public static function invoiceOrder(BuildRecord $operation, \DateTimeImmutable $date, bool $credit, array $articles): InvoiceOrder
    {
        $order = new InvoiceOrder();
        $order->kind = $credit ? DocumentType::CreditNote->value : '';
        $order->supplier = $operation->text('supplier');
        $order->number = $operation->text('number');
        $order->date = $date->format('Y-m-d');
        $order->dueDate = $operation->optionalDate('due')?->format('Y-m-d') ?? '';
        $order->orderReference = $credit ? $operation->text('credits') : ($operation->optionalText('order') ?? '');
        $order->lines = [];
        foreach ($operation->records('lines') as $line) {
            $article = $articles[$line->optionalText('article') ?? ''] ?? null;
            $order->lines[] = [
                'designation' => $line->optionalText('designation') ?? $article['designation'] ?? '',
                'unit' => $line->optionalText('unit') ?? $article['unit'] ?? '',
                'quantity' => (string) $line->decimal('quantity'),
                'price' => $line->money('price')->cents,
                'discount' => '',
                'rate' => (string) $line->decimal('rate'),
            ];
        }

        return $order;
    }

    /** @param array<array-key, string> $errors by the door's field */
    private static function refused(BuildRefusalCode $code, string $path, array $errors, string $fix): BuildFault
    {
        $field = (string) array_key_first($errors);

        return new BuildFault($code, self::path($path, $field), \sprintf('%s', $errors[$field] ?? 'La porte de Peyra refuse cet élément.'), $fix);
    }

    /** `lines.0.price` under `operations[3]` is `operations[3].lines[0].price`; `vatNumber` is `vat`. */
    private static function path(string $base, string $field): string
    {
        if ('' === $field || 'template' === $field || 'target' === $field) {
            return $base;
        }
        $parts = [];
        foreach (explode('.', self::FIELDS[$field] ?? $field) as $segment) {
            if (ctype_digit($segment)) {
                $parts[\count($parts) - 1] .= '['.$segment.']';
                continue;
            }
            $parts[] = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $segment));
        }

        return $base.'.'.implode('.', $parts);
    }
}
