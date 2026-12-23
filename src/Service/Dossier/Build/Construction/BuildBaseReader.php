<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\EntryLine;
use App\Entity\Accounting\EntrySubscription;
use App\Entity\Accounting\Journal;
use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Assets\FixedAsset;
use App\Entity\Banking\BankStatement;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Inventory\Article;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\MonthlyPayslip;
use App\Entity\Payroll\PayrollBody;
use App\Entity\Payroll\PayrollEstablishment;
use App\Entity\Payroll\PayrollItem;
use App\Entity\Payroll\PayrollRate;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\JournalType;
use App\Enum\Accounting\TemplateBase;
use App\Enum\Banking\PaymentDirection;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Payroll\PayslipStatus;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Dossier\DossierBuildRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Template\TemplateComputation;
use App\Service\Accounting\Template\VatRate;
use App\Service\Banking\Payment\Payments;
use App\Service\Dossier\Build\Format\BuildFormat;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Validation\BuildAccountingRules;
use App\Service\Dossier\Build\Validation\BuildBase;
use App\Service\Dossier\Build\Validation\BuildReferences;
use App\Service\Dossier\DossierContext;
use App\Service\Inventory\Stock\StockReader;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Plan\PayrollItemDraft;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Payroll\Settings\PayrollEstablishmentDraft;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\ThirdParty\ThirdPartyDraft;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the template a prolonged construction starts from (BuildBase, conception § 17.5.7) - its copy is identical, code
 * for code -, once, when the construction is created: its company as a chunk `societe` would give it - the exercise open and the one closed before it, the
 * accounts its reference chart lacks, its journals, banks, analytic axes, third parties and articles -, then what it
 * holds at its date: the treasury, the first bank statement left to reconcile, the dues of its open invoices, the advances, the stock followed, the subscriptions,
 * the fixed assets, the result to allocate, the purchases booked, the payroll (settings, own rubriques, employees as
 * their fiches give them, exits, figures of the payslips validated), the corporate tax of N-1 still owed, and the loans
 * of the constructions the template comes from.
 */
final readonly class BuildBaseReader
{
    private const array THIRD_PARTY_TEXTS = [
        'kind' => 'kind', 'name' => 'name', 'account' => 'account', 'auxiliary' => 'auxiliaryCode', 'siren' => 'siren',
        'vat' => 'vatNumber', 'street' => 'street', 'street2' => 'street2', 'postal_code' => 'postalCode', 'city' => 'city',
        'country' => 'country', 'contact' => 'contactName', 'email' => 'email', 'phone' => 'phone', 'method' => 'paymentMethod',
        'note' => 'note',
    ];

    /**
     * A third party's fields the format reads as codes, and their maximum length (BuildFormat::company()): what the
     * fiche accepts beyond them - a foreign postal code's space - is left out of the base, which only names it.
     */
    private const array THIRD_PARTY_CODES = ['auxiliary' => 12, 'siren' => 9, 'vat' => 20, 'postal_code' => 10, 'country' => 2];

    /** A text node's maximum length, by key (BuildFormat::company()). */
    private const array TEXT_MAX = [
        'name' => 120, 'street' => 120, 'street2' => 120, 'city' => 80, 'contact' => 80, 'email' => 120, 'phone' => 20, 'note' => 500,
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DossierContext $context,
        private AccountRepository $accounts,
        private LedgerReader $ledger,
        private Payments $payments,
        private StockReader $stock,
        private DossierBuildRepository $builds,
        private DossierBuildHistory $history,
    ) {
    }

    /** @return array<string, mixed> what BuildBase::fromArray() reads */
    public function read(Dossier $copy, BuildReferences $references): array
    {
        $loans = $this->loans($copy);

        return $this->context->within($copy, function () use ($copy, $references, $loans): array {
            $date = $copy->getDossierDate();
            $exercises = $this->exercises($copy, $date);
            $start = $exercises[0]['start'] ?? $date->format('Y-m-d');
            $from = new \DateTimeImmutable($start);

            return [
                'version' => BuildBase::VERSION,
                'date' => $date->format('Y-m-d'),
                'societe' => $this->company($copy, $exercises, $from, $references),
                'treasury' => $this->treasury($copy, $from, $date),
                'open_statement_end' => $this->openStatementEnd($copy)?->format('Y-m-d'),
                'dues' => $this->dues($copy),
                'advances' => $this->advances($copy, $from, $date),
                'stock' => $this->stockAt($copy, $date),
                'subscriptions' => $this->subscriptions($copy),
                'assets' => $this->assets($copy, $date),
                'result' => $this->balanceOf($copy, ['120000', '129000'], $from, $date)->negated()->cents,
                'retained' => $this->balanceOf($copy, ['110000', '119000'], $from, $date)->negated()->cents,
                'allocated' => $this->balanceOf($copy, ['120000', '129000'], $from, $date)->isZero(),
                'purchases' => $this->purchases($copy),
                'corporate_tax_owed' => $this->corporateTaxOwed($copy, $from)->cents,
                'loans' => $loans,
            ] + $this->payroll($copy, $date, $references);
        });
    }

    /**
     * The open exercise of the date, then the closed one just before it, as `exercises` gives them (two at most).
     *
     * @return list<array{code: string, start: string, end: string, closed: bool}>
     */
    private function exercises(Dossier $copy, \DateTimeImmutable $date): array
    {
        /** @var list<Exercise> $all */
        $all = $this->entityManager->getRepository(Exercise::class)->findBy(['dossier' => $copy], ['startsOn' => 'ASC']);
        $open = null;
        foreach ($all as $exercise) {
            if ($exercise->getStartsOn() <= $date && $date <= $exercise->getEndsOn()) {
                $open = $exercise;
            }
        }
        if (null === $open) {
            return [];
        }
        $list = [['code' => $open->getCode(), 'start' => $open->getStartsOn()->format('Y-m-d'), 'end' => $open->getEndsOn()->format('Y-m-d'), 'closed' => false]];
        foreach ($all as $exercise) {
            if ($exercise->isClosed() && $exercise->getEndsOn()->modify('+1 day') == $open->getStartsOn()) {
                $list[] = ['code' => $exercise->getCode(), 'start' => $exercise->getStartsOn()->format('Y-m-d'), 'end' => $exercise->getEndsOn()->format('Y-m-d'), 'closed' => true];
            }
        }

        return $list;
    }

    /**
     * @param list<array{code: string, start: string, end: string, closed: bool}> $exercises
     *
     * @return array<string, mixed> the chunk `societe` of the copy, its envelope left out
     */
    private function company(Dossier $copy, array $exercises, \DateTimeImmutable $start, BuildReferences $references): array
    {
        $company = $copy->getCompany();
        $siret = $company->getSiret();
        $fields = [
            'denomination' => self::cut($company->getDenomination(), 120),
            'legal_form' => $company->getLegalForm()->value,
            'capital' => self::amount($company->getCapital()),
            'siren' => substr($siret, 0, 9),
            'nic' => substr($siret, 9, 5),
            'naf_code' => $company->getNafCode(),
            'activity' => self::cut($company->getActivity(), 1000),
            'street' => self::cut($company->getStreet(), 120),
            'street2' => null === $company->getStreet2() ? null : self::cut($company->getStreet2(), 120),
            'postal_code' => $company->getPostalCode(),
            'city' => self::cut($company->getCity(), 80),
            'rcs_city' => null === $company->getRcsCity() ? null : self::cut($company->getRcsCity(), 80),
            'iban' => $company->getIban(),
            'vat_regime' => $company->getVatRegime()->value,
            'profit_tax_regime' => $company->getProfitTaxRegime()->value,
        ];
        $title = self::cut($copy->getLibraryTitle(), 120);
        $description = trim((string) $copy->getLibraryDescription());

        $reference = $references->accountsFor($start);
        $chart = [];
        /** @var list<Account> $accounts */
        $accounts = $this->entityManager->getRepository(Account::class)->findBy(['dossier' => $copy], ['number' => 'ASC']);
        foreach ($accounts as $account) {
            if (!isset($reference[$account->getNumber()])) {
                $chart[] = ['number' => $account->getNumber(), 'label' => self::cut('' === trim($account->getLabel()) ? $account->getNumber() : $account->getLabel(), 120)];
            }
        }
        $journals = [];
        $banks = [];
        /** @var list<Journal> $list */
        $list = $this->entityManager->getRepository(Journal::class)->findBy(['dossier' => $copy], ['code' => 'ASC']);
        foreach ($list as $journal) {
            $counterpart = $journal->getCounterpartAccount()?->getNumber();
            $journals[] = self::filled(['code' => $journal->getCode(), 'label' => self::cut($journal->getLabel(), 60), 'type' => $journal->getType()->value, 'counterpart' => $counterpart]);
            if (JournalType::Bank === $journal->getType() && null !== $counterpart) {
                $banks[] = ['account' => $counterpart, 'journal' => $journal->getCode()];
            }
        }
        $axes = [];
        /** @var list<AnalyticAxis> $list */
        $list = $this->entityManager->getRepository(AnalyticAxis::class)->findBy(['dossier' => $copy], ['code' => 'ASC']);
        foreach ($list as $axis) {
            $sections = [];
            /** @var list<AnalyticSection> $found */
            $found = $this->entityManager->getRepository(AnalyticSection::class)->findBy(['axis' => $axis], ['code' => 'ASC']);
            foreach ($found as $section) {
                $sections[] = ['code' => $section->getCode(), 'label' => self::cut($section->getLabel(), 80)];
            }
            $axes[] = ['code' => $axis->getCode(), 'label' => self::cut($axis->getLabel(), 80), 'sections' => $sections];
        }
        $thirdParties = [];
        /** @var list<ThirdParty> $list */
        $list = $this->entityManager->getRepository(ThirdParty::class)->findBy(['dossier' => $copy], ['code' => 'ASC']);
        foreach ($list as $party) {
            $draft = ThirdPartyDraft::of($party);
            $entry = ['code' => $party->getCode()];
            foreach (self::THIRD_PARTY_TEXTS as $key => $property) {
                $value = trim((string) $draft->{$property});
                if (isset(self::THIRD_PARTY_CODES[$key])) {
                    $value = mb_substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $value), 0, self::THIRD_PARTY_CODES[$key]);
                }
                if ('' !== $value) {
                    $entry[$key] = isset(self::TEXT_MAX[$key]) ? self::cut($value, self::TEXT_MAX[$key]) : $value;
                }
            }
            if ($party->isIndividual()) {
                $entry['individual'] = true;
            }
            if ('' !== $draft->termKind) {
                $entry['terms'] = self::filled(['kind' => $draft->termKind, 'days' => '' === $draft->termDays ? null : (int) $draft->termDays, 'day' => '' === $draft->termDay ? null : (int) $draft->termDay]);
            }
            $thirdParties[] = $entry;
        }
        $articles = [];
        /** @var list<Article> $list */
        $list = $this->entityManager->getRepository(Article::class)->findBy(['dossier' => $copy], ['code' => 'ASC']);
        foreach ($list as $article) {
            $articles[] = self::filled([
                'code' => $article->getCode(),
                'designation' => self::cut($article->getDesignation(), 120),
                'unit' => self::cut($article->getUnit(), 10),
                'price' => null === $article->getSalePrice() ? null : self::amount($article->getSalePrice()),
                'purchase_price' => null === $article->getPurchasePrice() ? null : self::amount($article->getPurchasePrice()),
                'rate' => null === $article->getVatRate() ? null : VatRate::canonical(BigDecimal::of($article->getVatRate())),
                'account' => $article->getRevenueAccount(),
                'stock' => $article->isStockTracked(),
                'method' => $article->getValuationMethod()->value,
                'minimum' => null === $article->getMinimumStock() ? null : (string) $article->getMinimumStock()->strippedOfTrailingZeros(),
            ]);
        }

        return self::filled([
            'company' => self::filled($fields),
            'library' => [
                'title' => '' === $title ? $company->getDenomination() : $title,
                'description' => self::cut('' === $description ? ('' === $title ? $company->getDenomination() : $title) : $description, 2000),
                'level' => ($copy->getLibraryLevel() ?? \App\Enum\Dossier\TemplateLevel::cases()[0])->value,
                'processes' => array_map(static fn (\BackedEnum $process): string => (string) $process->value, $copy->getLibraryProcesses()),
            ],
            'exercises' => $exercises,
            'dossier_date' => $copy->getDossierDate()->format('Y-m-d'),
            'chart' => [] === $chart ? null : $chart,
            'journals' => $journals,
            'banks' => $banks,
            'analytics' => [] === $axes ? null : ['axes' => $axes],
            'third_parties' => $thirdParties,
            'articles' => [] === $articles ? null : $articles,
        ]);
    }

    /** @return array<string, int> each bank's and till's balance at the date, in cents */
    private function treasury(Dossier $copy, \DateTimeImmutable $from, \DateTimeImmutable $date): array
    {
        $treasury = [];
        /** @var list<Journal> $journals */
        $journals = $this->entityManager->getRepository(Journal::class)->findBy(['dossier' => $copy]);
        foreach ($journals as $journal) {
            $account = $journal->getCounterpartAccount();
            if (null !== $account && \in_array($journal->getType(), [JournalType::Bank, JournalType::Cash], true)) {
                $treasury[$account->getNumber()] = $this->ledger->accountBalance($account, $from, $date, EntryScope::WithDrafts)->balance()->cents;
            }
        }

        return $treasury;
    }

    /** The end of the copy's first bank statement left to reconcile, or null when every statement is reconciled. */
    private function openStatementEnd(Dossier $copy): ?\DateTimeImmutable
    {
        $end = null;
        /** @var list<BankStatement> $statements */
        $statements = $this->entityManager->getRepository(BankStatement::class)->findBy(['dossier' => $copy]);
        foreach ($statements as $statement) {
            if (!$statement->isReconciled() && (null === $end || $statement->getEndsOn() < $end)) {
                $end = $statement->getEndsOn();
            }
        }

        return $end;
    }

    /**
     * What is left to settle of each open invoice, keyed as a settlement names it: « third party|number », the number
     * its entry's document, or the one an opening line's label starts with (« FA-118 du 12/12/2025 »).
     *
     * @return list<array{key: string, due: int, receivable: bool}>
     */
    private function dues(Dossier $copy): array
    {
        $dues = [];
        foreach ([PaymentDirection::Receipt, PaymentDirection::Disbursement] as $direction) {
            $receivable = PaymentDirection::Receipt === $direction;
            foreach ($this->payments->openInvoicesOf($copy, $direction) as $invoices) {
                foreach ($invoices as $invoice) {
                    $entry = $invoice->entry;
                    $party = null;
                    $lines = [];
                    foreach ($entry->getLines() as $line) {
                        $owed = $receivable ? $line->getDebit() : $line->getCredit();
                        $third = $line->getThirdParty();
                        if (null !== $third && $owed->isPositive() && $line->getAccount() === $third->getAccount()) {
                            $party = $third;
                            $lines[] = [$line, $owed];
                        }
                    }
                    if (null === $party) {
                        continue;
                    }
                    if (1 === \count($lines) && '' !== trim($entry->getDocument())) {
                        $dues[] = ['key' => $party->getCode().'|'.$entry->getDocument(), 'due' => $invoice->remaining()->cents, 'receivable' => $receivable];
                        continue;
                    }
                    $taken = $invoice->allocated;
                    foreach ($lines as [$line, $owed]) {
                        $number = 1 === preg_match('/^(.+?) du /u', $line->getLabel(), $match) ? $match[1] : $entry->getDocument();
                        $left = $owed->minus($taken);
                        $taken = $left->isNegative() ? $left->negated() : Money::zero();
                        if ($left->isPositive() && '' !== trim($number)) {
                            $dues[] = ['key' => $party->getCode().'|'.$number, 'due' => $left->cents, 'receivable' => $receivable];
                        }
                    }
                }
            }
        }

        return $dues;
    }

    /** @return array<string, list<array{amount: int, rate: null}>> the advances received (419100) and paid (409100) not imputed yet */
    private function advances(Dossier $copy, \DateTimeImmutable $from, \DateTimeImmutable $date): array
    {
        $advances = [];
        foreach ([BuildAccountingRules::CUSTOMER_ADVANCES => -1, BuildAccountingRules::SUPPLIER_ADVANCES => 1] as $number => $sign) {
            $account = $this->accounts->findOneByNumber($copy, (string) $number);
            if (null === $account) {
                continue;
            }
            /** @var list<EntryLine> $lines */
            $lines = $this->entityManager->createQueryBuilder()->select('l')->from(EntryLine::class, 'l')->join('l.entry', 'e')
                ->where('l.account = :account')->andWhere('l.thirdParty IS NOT NULL')
                ->andWhere('e.entryDate >= :from')->andWhere('e.entryDate <= :to')
                ->setParameter('account', $account)->setParameter('from', $from)->setParameter('to', $date)
                ->getQuery()->getResult();
            $balances = [];
            foreach ($lines as $line) {
                $code = (string) $line->getThirdParty()?->getCode();
                $balances[$code] = ($balances[$code] ?? Money::zero())->plus($line->getDebit())->minus($line->getCredit());
            }
            foreach ($balances as $code => $balance) {
                $advance = $sign > 0 ? $balance : $balance->negated();
                if ($advance->isPositive()) {
                    $advances[(string) $code][] = ['amount' => $advance->cents, 'rate' => null];
                }
            }
        }

        return $advances;
    }

    /** @return array<string, string> each article followed, its quantity at the date */
    private function stockAt(Dossier $copy, \DateTimeImmutable $date): array
    {
        $stock = [];
        /** @var list<Article> $articles */
        $articles = $this->entityManager->getRepository(Article::class)->findBy(['dossier' => $copy, 'stockTracked' => true]);
        foreach ($articles as $article) {
            $quantity = BigDecimal::zero();
            foreach ($this->stock->places($article, $date) as $place) {
                $quantity = $quantity->plus($place['quantity']);
            }
            $stock[$article->getCode()] = (string) $quantity;
        }

        return $stock;
    }

    /** @return list<array{supplier: string, first: string, day: int, count: int, pattern: string, gross: int, rate: string, registered: int}> */
    private function subscriptions(Dossier $copy): array
    {
        $list = [];
        /** @var list<EntrySubscription> $subscriptions */
        $subscriptions = $this->entityManager->getRepository(EntrySubscription::class)->findBy(['dossier' => $copy]);
        foreach ($subscriptions as $subscription) {
            $amount = $subscription->getAmount();
            $rate = $subscription->getVatRate();
            if (null === $amount || null === $rate) {
                continue;
            }
            $canonical = VatRate::canonical(BigDecimal::of($rate));
            $gross = TemplateBase::Net === $subscription->getTemplate()->getBase() ? TemplateComputation::split(TemplateBase::Net, $amount, BigDecimal::of($canonical))['gross'] : $amount;
            // The supplier the subscription names, else the one its entry template's lines name.
            $supplier = $subscription->getThirdParty();
            foreach ('' === $supplier ? $subscription->getTemplate()->getLines() : [] as $line) {
                $supplier = '' === $supplier ? $line->getThirdParty() : $supplier;
            }
            $list[] = [
                'supplier' => $supplier,
                'first' => $subscription->getFirstMonth()->format('Y-m-d'),
                'day' => $subscription->getDayOfMonth(),
                'count' => $subscription->getOccurrences(),
                'pattern' => $subscription->getDocumentPattern(),
                'gross' => $gross->cents,
                'rate' => $canonical,
                'registered' => $subscription->getGenerated(),
            ];
        }

        return $list;
    }

    /** @return array<string, array{in_service: string, disposed: bool}> */
    private function assets(Dossier $copy, \DateTimeImmutable $date): array
    {
        $assets = [];
        /** @var list<FixedAsset> $list */
        $list = $this->entityManager->getRepository(FixedAsset::class)->findBy(['dossier' => $copy]);
        foreach ($list as $asset) {
            $assets[$asset->getCode()] = ['in_service' => $asset->getInServiceOn()->format('Y-m-d'), 'disposed' => $asset->isDisposedBy($date)];
        }

        return $assets;
    }

    /** @return list<string> « supplier|number » of the purchases booked in the open exercise */
    private function purchases(Dossier $copy): array
    {
        $keys = [];
        $rows = $this->entityManager->createQueryBuilder()->select('DISTINCT t.code AS code, e.document AS document')->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')->join('e.journal', 'j')->join('l.thirdParty', 't')->join('e.exercise', 'x')
            ->where('e.dossier = :dossier')->andWhere('j.type = :purchases')->andWhere('x.closed = false')
            ->setParameter('dossier', $copy)->setParameter('purchases', JournalType::Purchases)
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $code = \is_array($row) && \is_string($row['code'] ?? null) ? $row['code'] : '';
            $document = \is_array($row) && \is_string($row['document'] ?? null) ? trim($row['document']) : '';
            if ('' !== $code && '' !== $document) {
                $keys[] = $code.'|'.$document;
            }
        }

        return $keys;
    }

    /** N-1's corporate tax its opening carries (444000 in the opening entries), which the month of its legal day pays. */
    private function corporateTaxOwed(Dossier $copy, \DateTimeImmutable $start): Money
    {
        $owed = Money::zero();
        /** @var list<EntryLine> $lines */
        $lines = $this->entityManager->createQueryBuilder()->select('l')->from(EntryLine::class, 'l')->join('l.entry', 'e')->join('e.journal', 'j')->join('l.account', 'a')
            ->where('e.dossier = :dossier')->andWhere('j.type = :opening')->andWhere('a.number = :state')->andWhere('e.entryDate >= :start')
            ->setParameter('dossier', $copy)->setParameter('opening', JournalType::Opening)->setParameter('state', CorporateTaxReturns::STATE_ACCOUNT)->setParameter('start', $start)
            ->getQuery()->getResult();
        foreach ($lines as $line) {
            $owed = $owed->plus($line->getCredit())->minus($line->getDebit());
        }

        return $owed;
    }

    /**
     * The payroll of the copy: its settings, its own rubriques (those the standard plan and its agreement do not give),
     * its employees as their fiches give them (a draft per row of terms), their exits, the figures of each payslip
     * validated and the last month they cover.
     *
     * @return array{payroll: ?array<string, mixed>, employees: list<list<array<string, mixed>>>, exits: list<array{number: string, draft: array<string, mixed>}>, payslips: array<string, list<array{month: string, figures: array<string, int>}>>, payroll_to: ?string}
     */
    private function payroll(Dossier $copy, \DateTimeImmutable $date, BuildReferences $references): array
    {
        $none = ['payroll' => null, 'employees' => [], 'exits' => [], 'payslips' => [], 'payroll_to' => null];
        $establishment = $this->entityManager->getRepository(PayrollEstablishment::class)->findOneBy(['dossier' => $copy]);
        if (!$establishment instanceof PayrollEstablishment) {
            return $none;
        }
        $bodies = [];
        /** @var list<PayrollBody> $list */
        $list = $this->entityManager->getRepository(PayrollBody::class)->findBy(['dossier' => $copy], ['id' => 'ASC']);
        foreach ($list as $body) {
            $bodies[] = ['kind' => $body->getKind()->value, 'name' => $body->getName(), 'reference' => $body->getReference(), 'account' => $body->getAccount()];
        }
        $standard = [];
        foreach (PayrollPlanInstaller::standardFor($references->payrollPlan['items'] ?? [], $establishment->getAgreement(), $references->regulatoryAt, $copy->getDossierDate()) as $item) {
            $standard[$item['draft']->code] = $item['draft'];
        }
        $items = [];
        /** @var list<PayrollItem> $list */
        $list = $this->entityManager->getRepository(PayrollItem::class)->findBy(['dossier' => $copy], ['sortOrder' => 'ASC']);
        foreach ($list as $item) {
            $draft = PayrollItemDraft::of($item);
            $known = $standard[$item->getCode()] ?? null;
            // The dossier's own split of the branch's provident scheme is said; any other standard rubrique is known.
            if (null !== $known && (!PayrollRate::readsShare($item->getEmployerRate()->getSource(), $item->getEmployerRate()->getReferenceKey()) || $known->employerValue === $draft->employerValue)) {
                continue;
            }
            $draft->body = '';
            $items[] = ['draft' => BuildBase::props($draft), 'body' => $item->getBody()?->getKind()->value];
        }

        $employees = [];
        $exits = [];
        /** @var list<Employee> $list */
        $list = $this->entityManager->getRepository(Employee::class)->findBy(['dossier' => $copy], ['registrationNumber' => 'ASC']);
        foreach ($list as $employee) {
            $drafts = [];
            foreach ($employee->getTerms() as $terms) {
                $drafts[] = BuildBase::props(EmployeeDraft::of($employee, $terms));
            }
            if ([] === $drafts) {
                continue;
            }
            $employees[] = $drafts;
            if (null !== $employee->getExitOn()) {
                $exits[] = ['number' => $employee->getRegistrationNumber(), 'draft' => BuildBase::props(ExitDraft::of($employee))];
            }
        }

        $payslips = [];
        $last = null;
        /** @var list<MonthlyPayslip> $list */
        $list = $this->entityManager->getRepository(MonthlyPayslip::class)->findBy(['dossier' => $copy, 'status' => PayslipStatus::Validated], ['month' => 'ASC']);
        foreach ($list as $payslip) {
            $frozen = $payslip->getFrozen();
            if (null === $frozen || $payslip->getMonth() > $date) {
                continue;
            }
            $payslips[$payslip->getEmployee()->getRegistrationNumber()][] = ['month' => $payslip->getMonth()->format('Y-m'), 'figures' => PayslipSnapshot::monthFigures($frozen), 'charged' => array_map(strval(...), PayslipSnapshot::chargedBases($frozen))];
            $end = $payslip->getMonth()->modify('last day of this month');
            if ($end <= $date && (null === $last || $end > $last)) {
                $last = $end;
            }
        }
        $draft = PayrollEstablishmentDraft::of($establishment);

        return [
            'payroll' => ['agreement' => '' === $draft->agreement ? null : $draft->agreement, 'establishment' => BuildBase::props($draft), 'bodies' => $bodies, 'items' => $items],
            'employees' => $employees,
            'exits' => $exits,
            'payslips' => $payslips,
            'payroll_to' => $last?->format('Y-m-d'),
        ];
    }

    /**
     * The loans of the constructions the template comes from - its own when it was built with Claude, and theirs in
     * turn -, each with the day it was released: Peyra keeps no fiche of a loan, so a template built otherwise has none.
     *
     * @return list<array<string, mixed>>
     */
    private function loans(Dossier $source): array
    {
        $build = $this->builds->findOneByTemplate($source);
        if (null === $build) {
            return [];
        }
        $loans = [];
        $inherited = $build->getBase()['loans'] ?? [];
        foreach (\is_array($inherited) ? $inherited : [] as $loan) {
            if (\is_array($loan)) {
                $loans[] = $loan;
            }
        }
        $keys = array_keys(BuildFormat::loan()->fields);
        $keys = array_map(static fn (string $key): string => rtrim($key, '?'), $keys);
        foreach ($this->history->pairs($build) as [$document]) {
            $chunk = $document->chunk;
            if ($chunk instanceof OpeningChunk) {
                foreach ($chunk->loans as $loan) {
                    $loans[] = $loan->raw();
                }
            } elseif ($chunk instanceof OperationsChunk) {
                foreach ($chunk->operations as $operation) {
                    if (BuildOperationKind::Loan === $operation->kind) {
                        $loans[] = array_intersect_key($operation->facts->raw(), array_flip($keys)) + ['released_on' => $operation->date->format('Y-m-d')];
                    }
                }
            }
        }

        return $loans;
    }

    /** @param list<string> $numbers */
    private function balanceOf(Dossier $copy, array $numbers, \DateTimeImmutable $from, \DateTimeImmutable $date): Money
    {
        $balance = Money::zero();
        foreach ($numbers as $number) {
            $account = $this->accounts->findOneByNumber($copy, $number);
            if (null !== $account) {
                $balance = $balance->plus($this->ledger->accountBalance($account, $from, $date, EntryScope::WithDrafts)->balance());
            }
        }

        return $balance;
    }

    private static function amount(Money $money): string
    {
        return (string) $money->abs()->toDecimal();
    }

    private static function cut(string $text, int $max): string
    {
        return mb_substr(trim($text), 0, $max);
    }

    /**
     * The entries whose value is given: a key left null is left out, as an optional key is.
     *
     * @param array<string, mixed> $entries
     *
     * @return array<string, mixed>
     */
    private static function filled(array $entries): array
    {
        return array_filter($entries, static fn (mixed $value): bool => null !== $value && '' !== $value);
    }
}
