<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Accounting\JournalType;
use App\Enum\Accounting\TemplateBase;
use App\Enum\Assets\DepreciationMethod;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Subscription\SubscriptionSchedule;
use App\Service\Accounting\Template\TemplateComputation;
use App\Service\Accounting\Template\VatRate;
use App\Service\Assets\Depreciation\DecliningCoefficients;
use App\Service\Assets\Depreciation\DepreciationPlan;
use App\Service\Assets\Depreciation\ExerciseWindows;
use App\Service\Assets\Depreciation\PlanInput;
use App\Service\Assets\FixedAssetValues;
use App\Service\Banking\Reconciliation\BankLineEntry;
use App\Service\Closing\Inventory\Assistant\StocksAssistant;
use App\Service\Closing\Inventory\LoanDates;
use App\Service\Document\Generator\InvoiceCalculator;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\BuildOperation;
use App\Service\Dossier\Build\Format\Chunk\CompanyChunk;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OpeningChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Format\ComputedByPeyra;
use App\Service\Dossier\Demo\DemoFixedAssetFile;
use App\Service\Finance\Investment\LoanMode;
use App\Service\Finance\Investment\LoanSchedule;
use App\Service\Regulatory\MissingRegulatoryValue;
use App\Service\Sales\SalesComputation;
use App\Service\Sales\SalesLine;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use App\Service\Tax\Corporate\CorporateTaxCalculator;
use App\Service\Tax\Corporate\CorporateTaxRounding;
use App\Service\Tax\Corporate\CorporateTaxRules;
use App\Service\Tax\Vat\VatBooks;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Family 5 of the validator, the accounting coherence (conception § 17.4.2), and the preview of what Peyra will compute
 * (BuildPreview). The chunks accepted are played again, in their order, for what they leave - the dossier in memory
 * and its doors (BuildRehearsal), the dues of the invoices, the stock of the articles followed, the treasury -, then the
 * chunk under validation is played and refused at its first fault:
 *
 * - an allowed balancing account (110000, 119000 or a bank of the dossier); an income statement in classes 6 and 7;
 * - an `entry` balanced, off the accounts Peyra computes (ComputedByPeyra::ENTRY_ROOTS);
 * - the account's class for the nature: a purchase or a subscription in 6, a fixed asset in 2, a till's takings in 7;
 * - a VAT rate in force on the day (`fiscal.vat.rates`, or 0), and allowed for the category: a foreign supplier names
 *   its category, `intracommunity` is a supplier of another member state, `import` a supplier outside the Union, a
 *   category asks the French rate self-assessed, and a sale to a foreign customer carries no VAT;
 * - a settlement of an invoice not settled yet, never beyond what is due; a credit note never beyond its invoice;
 * - the stock of an article followed never below zero, a till never below zero;
 * - a disposal of a fixed asset in service; a loan's first installment and a subscription's first month in the
 *   exercise or before;
 * - an allocation within the distributable profit (the result of N-1 and the retained earnings);
 * - the doors of the screens played at blank (BuildRehearsal), the missions' pièces included.
 *
 * The opening's social debts are derived by the payroll (BuildPayrollRules) and handed in.
 */
final class BuildAccountingRules
{
    private const array BALANCING = ['110000', '119000'];
    /** The stock account of an opening stock's line that names none (`stock[].account`). */
    public const string STOCK_ACCOUNT = '310000';
    /** Advances received from customers, paid to suppliers (§ 17.3.4, `advance`). */
    public const string CUSTOMER_ADVANCES = '419100';
    public const string SUPPLIER_ADVANCES = '409100';
    private const array VAT_RATES = ['normal', 'intermediate', 'reduced', 'super_reduced'];

    private BuildReferences $references;
    private bool $current = false;

    private ?BuildRehearsal $rehearsal = null;
    /** @var list<array{account: string, label: string, credit: Money}> */
    private array $openingDebts = [];
    private ?\DateTimeImmutable $openStart = null;
    /** @var list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> the closed exercises, start and end */
    private array $closed = [];
    private ?\DateTimeImmutable $openEnd = null;
    /** @var array<array-key, array{kind: ThirdPartyKind, country: string, collective: string}> */
    private array $thirdParties = [];
    /** @var array<array-key, array{designation: string, unit: string, tracked: bool, price: ?Money, rate: ?string}> */
    private array $articles = [];
    /** @var array<array-key, true> */
    private array $banks = [];
    /** @var array<array-key, true> the cash journals' counterparts that are no bank */
    private array $tills = [];
    /** @var array<array-key, Money> the banks' and tills' balances */
    private array $treasury = [];
    /** @var array<array-key, BigDecimal> the articles followed in stock */
    private array $stock = [];
    /**
     * @var array<array-key, array{due: Money, receivable: bool, rates: ?list<string>}> what is left to settle, by « third
     *                                                                                    party|number » or `ref`, with the
     *                                                                                    invoice's VAT rates when Peyra knows them
     */
    private array $dues = [];
    /** @var array<array-key, list<array{amount: Money, rate: ?string}>> each third party's advances not imputed yet, oldest first */
    private array $advances = [];
    /** @var list<array{supplier: string, first: \DateTimeImmutable, day: int, count: int, pattern: string, gross: Money, rate: string, registered: int}> */
    private array $subscriptions = [];
    private bool $allocated = false;
    /** @var array<array-key, array{inService: \DateTimeImmutable, disposed: bool}> */
    private array $assets = [];
    private Money $result;
    private Money $retained;

    /** @var list<array{account: string, label: string, debit: Money, credit: Money, thirdParty?: string, due?: ?\DateTimeImmutable}> */
    private array $derived = [];
    /** @var ?array{account: string, debit: Money, credit: Money} */
    private ?array $balancing = null;
    /** @var list<array{path: string, kind: string, thirdParty: string, number: string, excludingTax: Money, vat: Money, includingTax: Money}> */
    private array $pieces = [];
    /** @var list<array{month: string, account: string, balance: Money}> */
    private array $cash = [];
    /** @var list<array{path: string, amount: Money}> */
    private array $settlements = [];
    /** @var list<array{path: string, name: string, amount: Money, rate: ?string, account: ?string}> */
    private array $amounts = [];

    private function __construct(BuildReferences $references)
    {
        $this->references = $references;
        $this->result = Money::zero();
        $this->retained = Money::zero();
    }

    /**
     * The chunk's first fault of family 5 (thrown), or the preview of what Peyra will compute from it.
     *
     * @param list<array{account: string, label: string, credit: Money}> $openingDebts the social debts the payroll derives (BuildPayrollRules)
     */
    public static function check(BuildDocument $document, BuildIndex $index, BuildReferences $references, array $openingDebts = []): BuildPreview
    {
        $rules = new self($references);
        $rules->openingDebts = $openingDebts;
        if (null !== $references->base) {
            try {
                $rules->prolong($references->base, $index);
            } catch (BuildFault) {
                // Checked whole when the construction was created (prolongation()): what it leaves is read up to there.
            }
        }
        foreach ($references->accepted as $accepted) {
            try {
                $rules->play($accepted, $index);
            } catch (BuildFault) {
                // Accepted under these rules: what it leaves is read up to there.
            }
        }
        $rules->current = true;
        $rules->play($document, $index);

        return new BuildPreview($rules->derived, $rules->balancing, $rules->pieces, $rules->cash, settlements: $rules->settlements, amounts: $rules->amounts);
    }

    /**
     * The copy a prolonged construction starts from, played as its company and taken where its opening and its months
     * left it: the treasury, the stock, the dues, the advances, the subscriptions, the fixed assets, the result.
     *
     * @throws BuildFault at the first door of its company that refuses (the copy cannot be prolonged)
     */
    public static function prolongation(BuildBase $base, BuildIndex $index, BuildReferences $references): void
    {
        (new self($references))->prolong($base, $index);
    }

    private function prolong(BuildBase $base, BuildIndex $index): void
    {
        $chunk = $base->company->chunk;
        if (!$chunk instanceof CompanyChunk) {
            throw new \LogicException('A base has its company.');
        }
        $this->company($chunk, $base->company->record, $index);
        foreach ($base->treasury as $account => $balance) {
            if (isset($this->treasury[$account])) {
                $this->treasury[$account] = $balance;
            }
        }
        foreach ($base->stock as $article => $quantity) {
            if (isset($this->stock[$article])) {
                $this->stock[$article] = $quantity;
            }
        }
        foreach ($base->dues as $key => $due) {
            $this->dues[$key] = ['due' => $due['due'], 'receivable' => $due['receivable'], 'rates' => null];
        }
        $this->advances = $base->advances;
        $this->subscriptions = $base->subscriptions;
        $this->assets = $base->assets;
        $this->result = $base->result;
        $this->retained = $base->retained;
        $this->allocated = $base->allocated;
    }

    private function play(BuildDocument $document, BuildIndex $index): void
    {
        $chunk = $document->chunk;
        if ($chunk instanceof CompanyChunk) {
            $this->company($chunk, $document->record, $index);
        } elseif ($chunk instanceof OpeningChunk && null !== $this->rehearsal) {
            $this->opening($chunk, $document->record, $this->rehearsal);
        } elseif ($chunk instanceof OperationsChunk && null !== $this->rehearsal) {
            $this->operations($chunk, $document->record, $this->rehearsal);
        } elseif ($chunk instanceof MissionsChunk && null !== $this->rehearsal) {
            $this->missions($document->record, $this->rehearsal);
        }
    }

    /**
     * The pièces of the missions, purchases that arrive when the teacher moves the date on (conception § 17.3.5): each
     * through the generator's door at blank, each rate in force on its day; previewed with their totals.
     */
    private function missions(BuildRecord $record, BuildRehearsal $rehearsal): void
    {
        foreach ($record->records('missions') as $i => $mission) {
            foreach ($mission->records('pieces') as $j => $piece) {
                $at = 'missions['.$i.'].pieces['.$j.']';
                $date = $piece->date('date');
                foreach ($piece->records('lines') as $k => $line) {
                    $this->rate($line->decimal('rate'), $date, $at.'.lines['.$k.'].rate');
                }
                $invoice = $rehearsal->checkInvoice($piece, $date, false, $this->articles, $at);
                if ($this->current) {
                    $printed = InvoiceCalculator::print($invoice, $invoice->dueDate);
                    $this->pieces[] = ['path' => $at, 'kind' => 'mission_piece', 'thirdParty' => $piece->text('supplier'), 'number' => $piece->text('number'), 'excludingTax' => $printed->totalExcludingTax, 'vat' => $printed->totalVat, 'includingTax' => $printed->totalIncludingTax];
                }
            }
        }
    }

    private function company(CompanyChunk $chunk, BuildRecord $record, BuildIndex $index): void
    {
        foreach ($chunk->company->exercises as $exercise) {
            if (!$exercise['closed']) {
                $this->openStart = $exercise['start'];
                $this->openEnd = $exercise['end'];
            } else {
                $this->closed[] = [$exercise['start'], $exercise['end']];
            }
        }
        $rehearsal = new BuildRehearsal($chunk, $index->accounts);
        $this->rehearsal = $rehearsal;
        foreach ($record->records('banks') as $bank) {
            $this->banks[$bank->text('account')] = true;
            $this->treasury[$bank->text('account')] = Money::zero();
        }
        foreach ($chunk->chart->journals as $journal) {
            if (JournalType::Cash === $journal['type'] && null !== $journal['counterpart'] && !isset($this->banks[$journal['counterpart']])) {
                $this->tills[$journal['counterpart']] = true;
                $this->treasury[$journal['counterpart']] = Money::zero();
            }
        }
        foreach ($chunk->thirdParties->drafts as $i => $draft) {
            $thirdParty = $rehearsal->addThirdParty($draft, 'third_parties['.$i.']');
            $kind = $thirdParty->getKind();
            $this->thirdParties[$thirdParty->getCode()] = [
                'kind' => $kind,
                'country' => $thirdParty->getCountry(),
                'collective' => $thirdParty->getAccount()?->getNumber() ?? match ($kind) {
                    ThirdPartyKind::Customer => '411000',
                    ThirdPartyKind::Supplier => '401000',
                    default => '467000',
                },
            ];
        }
        foreach ($chunk->articles as $i => $draft) {
            $fields = $rehearsal->checkArticle($draft, 'articles['.$i.']');
            $this->articles[$fields->code] = ['designation' => $fields->designation, 'unit' => $fields->unit, 'tracked' => $fields->stockTracked, 'price' => $fields->salePrice, 'rate' => $fields->vatRate];
            if ($fields->stockTracked) {
                $this->stock[$fields->code] = BigDecimal::zero();
            }
        }
    }

    private function opening(OpeningChunk $chunk, BuildRecord $record, BuildRehearsal $rehearsal): void
    {
        $opening = $chunk->opening;
        $balancingAccount = $opening->text('balancing_account');
        if (!\in_array($balancingAccount, self::BALANCING, true) && !isset($this->banks[$balancingAccount])) {
            $this->fault(BuildRefusalCode::BalancingAccount, 'opening.balancing_account', \sprintf('Le compte %s ne peut pas recevoir l’écart d’ouverture.', $balancingAccount), 'Nomme 110000 (report à nouveau créditeur), 119000 (débiteur) ou une banque du dossier.');
        }

        $result = Money::zero();
        foreach ($chunk->previousExercise->records('income_statement') as $i => $line) {
            $account = $line->text('account');
            if (!\in_array($account[0], ['6', '7'], true)) {
                $this->fault(BuildRefusalCode::AccountClass, 'previous_exercise.income_statement['.$i.'].account', \sprintf('Le compte %s n’est ni une charge (classe 6) ni un produit (classe 7).', $account), 'Le compte de résultat ne porte que des comptes de classes 6 et 7 ; le reste va à la balance d’ouverture.');
            }
            $result = $result->plus($line->optionalMoney('credit') ?? Money::zero())->minus($line->optionalMoney('debit') ?? Money::zero());
        }
        $this->result = $result;
        $this->previousTax($chunk);

        $derived = [];
        $add = static function (string $account, string $label, Money $balance, ?string $thirdParty = null, ?\DateTimeImmutable $due = null) use (&$derived): void {
            if ($balance->isZero()) {
                return;
            }
            $line = ['account' => $account, 'label' => $label, 'debit' => $balance->isPositive() ? $balance : Money::zero(), 'credit' => $balance->isNegative() ? $balance->negated() : Money::zero()];
            if (null !== $thirdParty) {
                $line['thirdParty'] = $thirdParty;
                $line['due'] = $due;
            }
            $derived[] = $line;
        };

        foreach ($chunk->fixedAssets->drafts as $i => $draft) {
            $values = $rehearsal->checkFixedAsset($draft, 'fixed_assets['.$i.']');
            $this->assets[$values->code] = ['inService' => $values->inServiceOn, 'disposed' => false];
            $cost = $values->price->plus($values->incidentalCosts);
            $add($values->account->getNumber(), 'Immobilisation '.$values->code, $cost);
            $cumul = $this->cumulAt($values, $rehearsal->exercises, $this->openStart?->modify('-1 day'), 'fixed_assets['.$i.']');
            if (null !== $values->depreciationAccount) {
                $add($values->depreciationAccount->getNumber(), 'Amortissements '.$values->code, $cumul->negated());
            }
        }

        foreach ($chunk->loans as $i => $loan) {
            $add($loan->optionalText('account') ?? '164000', 'Emprunt '.$loan->text('code'), self::owedAt($loan, $loan->date('released_on'), $this->openStart ?? $loan->date('released_on'))->negated());
            $this->afterExercise($loan->date('first_due_on'), 'loans['.$i.'].first_due_on', 'La première échéance de l’emprunt');
        }

        /** @var array<string, Money> $stocks by stock account */
        $stocks = [];
        /** @var array<string, Money> $impairments by impairment account */
        $impairments = [];
        $tracked = fn (string $code): ?bool => isset($this->articles[$code]) ? $this->articles[$code]['tracked'] : null;
        foreach ($chunk->stock as $i => $line) {
            $at = 'stock['.$i.']';
            $account = $line->optionalText('account') ?? self::STOCK_ACCOUNT;
            if (!\in_array(substr($account, 0, 2), ['31', '32', '37'], true)) {
                $this->fault(BuildRefusalCode::AccountClass, $at.'.account', \sprintf('Le compte %s n’est pas un stock d’articles achetés (31, 32 ou 37).', $account), 'Un stock d’ouverture va en 31 (matières), 32 (approvisionnements) ou 37 (marchandises) ; les en-cours et les produits (33, 34, 35) se donnent sur une ligne de `opening.lines`.');
            }
            if (null === $rehearsal->account($account)) {
                $this->fault(BuildRefusalCode::AccountUnknown, $at.'.account', \sprintf('Le compte de stock %s n’est pas dans le plan.', $account), 'Nomme un compte de stock du plan (`account`), ou ajoute-le à `chart` du morceau `societe`.');
            }
            if (null !== $this->openStart) {
                $rehearsal->checkStockEntry($line, $this->openStart, $tracked, $at);
            }
            $value = $line->money('unit_cost')->times($line->decimal('quantity'), RoundingMode::HalfUp);
            $stocks[$account] = ($stocks[$account] ?? Money::zero())->plus($value);
            $rate = $line->optionalDecimal('impairment_rate');
            if (null !== $rate) {
                $depreciation = StocksAssistant::depreciationAccountOf($account);
                if (null === $rehearsal->account($depreciation)) {
                    $this->fault(BuildRefusalCode::AccountUnknown, $at.'.impairment_rate', \sprintf('La dépréciation du compte %s va au compte %s, qui n’est pas dans le plan.', $account, $depreciation), \sprintf('Ajoute %s à `chart` du morceau `societe`, ou range le stock sur un compte de stock dont la dépréciation existe.', $depreciation));
                }
                $impairments[$depreciation] = ($impairments[$depreciation] ?? Money::zero())->plus($value->times($rate->dividedBy(100, 6), RoundingMode::HalfUp));
            }
            if (isset($this->stock[$line->text('article')])) {
                $this->stock[$line->text('article')] = $this->stock[$line->text('article')]->plus($line->decimal('quantity'));
            }
        }
        ksort($stocks, \SORT_STRING);
        ksort($impairments, \SORT_STRING);
        foreach ($stocks as $account => $value) {
            $add((string) $account, 'Stock d’ouverture', $value);
        }
        foreach ($impairments as $account => $value) {
            $add((string) $account, 'Dépréciation du stock d’ouverture', $value->negated());
        }

        foreach ($chunk->openInvoices as $i => $invoice) {
            $third = $this->thirdParties[$invoice->text('third_party')] ?? null;
            $rehearsal->checkOpeningLine($third['collective'] ?? '411000', $invoice->text('third_party'), 'open_invoices['.$i.'].third_party');
            $receivable = ThirdPartyKind::Customer === ($third['kind'] ?? null);
            $this->dues[$invoice->text('third_party').'|'.$invoice->text('number')] = ['due' => $invoice->money('amount'), 'receivable' => $receivable, 'rates' => null];
            $add($third['collective'] ?? ($receivable ? '411000' : '401000'), \sprintf('%s du %s', $invoice->text('number'), $invoice->date('date')->format('d/m/Y')), $receivable ? $invoice->money('amount') : $invoice->money('amount')->negated(), $invoice->text('third_party'), $invoice->date('due'));
        }

        foreach ($chunk->subscriptions as $i => $subscription) {
            $at = 'subscriptions['.$i.']';
            $rehearsal->checkSubscription($subscription, $at);
            $this->accountClass($subscription->text('account'), ['6'], $at.'.account', 'Un abonnement est une charge : son compte est de classe 6.');
            $this->rate($subscription->decimal('rate'), $subscription->date('first_month'), $at.'.rate');
            $this->afterExercise($subscription->date('first_month'), $at.'.first_month', 'Le premier mois de l’abonnement');
            $rate = VatRate::canonical($subscription->decimal('rate'));
            $this->subscriptions[] = ['supplier' => $subscription->text('supplier'), 'first' => $subscription->date('first_month'), 'day' => $subscription->int('day'), 'count' => $subscription->int('occurrences'), 'pattern' => $subscription->text('pattern'), 'gross' => TemplateComputation::split(TemplateBase::Net, $subscription->money('amount'), BigDecimal::of($rate))['gross'], 'rate' => $rate, 'registered' => 0];
        }

        $add($result->isNegative() ? '129000' : '120000', 'Résultat de l’exercice précédent', $result->negated());
        foreach ($this->openingDebts as $debt) {
            $add($debt['account'], $debt['label'], $debt['credit']->negated());
        }

        $total = Money::zero();
        foreach ($derived as $line) {
            $total = $total->plus($line['debit'])->minus($line['credit']);
        }
        foreach ($opening->records('lines') as $i => $line) {
            $rehearsal->checkOpeningLine($line->text('account'), $line->optionalText('third_party'), 'opening.lines['.$i.'].third_party');
            $balance = ($line->optionalMoney('debit') ?? Money::zero())->minus($line->optionalMoney('credit') ?? Money::zero());
            $total = $total->plus($balance);
            $account = $line->text('account');
            if (isset($this->treasury[$account])) {
                $this->treasury[$account] = $this->treasury[$account]->plus($balance);
            }
            if (\in_array($account, self::BALANCING, true)) {
                $this->retained = $this->retained->minus($balance);
            }
            $third = $line->optionalText('third_party');
            $given = $line->optionalDecimal('rate');
            $advanceLine = null !== $third && \in_array($account, [self::CUSTOMER_ADVANCES, self::SUPPLIER_ADVANCES], true);
            if (null !== $given) {
                if (!$advanceLine) {
                    $this->fault(BuildRefusalCode::VatCategory, 'opening.lines['.$i.'].rate', 'Seul un acompte de l’ouverture (419100, 409100) porte un taux de TVA.', 'Retire `rate` de cette ligne.');
                } elseif (null !== $this->openStart) {
                    $this->rate($given, $this->openStart, 'opening.lines['.$i.'].rate');
                }
            }
            if ($advanceLine) {
                // An advance received is a credit on 419100, an advance paid a debit on 409100, HT when its VAT was declared
                // (`rate`, given back at its imputation), whole otherwise.
                $advance = self::CUSTOMER_ADVANCES === $account ? $balance->negated() : $balance;
                if ($advance->isPositive()) {
                    $this->advances[(string) $third][] = ['amount' => null === $given ? $advance : $advance->plus($advance->times(BigDecimal::of(VatRate::canonical($given))->dividedBy(100, 4), RoundingMode::HalfUp)), 'rate' => null === $given ? null : VatRate::canonical($given)];
                }
            }
        }
        $carried = $total->negated();
        if (isset($this->treasury[$balancingAccount])) {
            $this->treasury[$balancingAccount] = $this->treasury[$balancingAccount]->plus($carried);
        }
        if (\in_array($balancingAccount, self::BALANCING, true)) {
            $this->retained = $this->retained->minus($carried);
        }
        foreach ($this->tills as $till => $true) {
            if ($this->treasury[$till]->isNegative()) {
                $this->fault(BuildRefusalCode::CashNegative, 'opening.lines', \sprintf('La caisse %s ouvre à %s.', $till, FrenchFormat::amountInEuros($this->treasury[$till])), 'Une caisse n’est jamais négative : corrige son solde d’ouverture.');
            }
        }

        if ($this->current) {
            $this->derived = $derived;
            $this->balancing = ['account' => $balancingAccount, 'debit' => $carried->isPositive() ? $carried : Money::zero(), 'credit' => $carried->isNegative() ? $carried->negated() : Money::zero()];
        }
    }

    private function operations(OperationsChunk $chunk, BuildRecord $record, BuildRehearsal $rehearsal): void
    {
        $this->subscriptionDues($chunk->to);
        $operations = $chunk->operations;
        $order = array_keys($operations);
        usort($order, static fn (int $a, int $b): int => [$operations[$a]->date, $a] <=> [$operations[$b]->date, $b]);

        $month = $chunk->from->modify('last day of this month');
        foreach ($order as $i) {
            $operation = $operations[$i];
            while ($operation->date > $month) {
                $this->closeMonth($month);
                $month = $month->modify('first day of next month')->modify('last day of this month');
            }
            $this->operation($operation, 'operations['.$i.']', $rehearsal);
        }
        while ($month <= $chunk->to->modify('last day of this month')) {
            $this->closeMonth($month);
            $month = $month->modify('first day of next month')->modify('last day of this month');
        }
    }

    /**
     * The occurrences of the subscriptions up to the chunk's end, generated before its operations at installation: each a
     * supplier's invoice due under the document its pattern gives (« LOY-2026-01 »), which a settlement names.
     */
    private function subscriptionDues(\DateTimeImmutable $until): void
    {
        foreach ($this->subscriptions as $i => $subscription) {
            foreach (SubscriptionSchedule::dueUntil($subscription['first'], $subscription['day'], $subscription['count'], $subscription['registered'], $until) as $rank) {
                $date = SubscriptionSchedule::dateOf($subscription['first'], $subscription['day'], $rank);
                $this->dues[$subscription['supplier'].'|'.SubscriptionSchedule::documentOf($subscription['pattern'], $date, $rank)] = ['due' => $subscription['gross'], 'receivable' => false, 'rates' => [$subscription['rate']]];
                $this->subscriptions[$i]['registered'] = $rank;
            }
        }
    }

    private function closeMonth(\DateTimeImmutable $end): void
    {
        if (!$this->current) {
            return;
        }
        foreach ($this->treasury as $account => $balance) {
            $this->cash[] = ['month' => $end->format('Y-m'), 'account' => (string) $account, 'balance' => $balance];
        }
    }

    private function operation(BuildOperation $operation, string $at, BuildRehearsal $rehearsal): void
    {
        $facts = $operation->facts;
        $date = $operation->date;
        switch ($operation->kind) {
            case BuildOperationKind::Purchase:
            case BuildOperationKind::PurchaseCredit:
            case BuildOperationKind::Asset:
                $this->purchase($operation, $at, $rehearsal);
                break;
            case BuildOperationKind::Sale:
            case BuildOperationKind::SaleCredit:
                $this->sale($operation, $at);
                break;
            case BuildOperationKind::CashSales:
                $this->cashSales($facts, $date, $at);
                break;
            case BuildOperationKind::Settlement:
                $this->settlement($facts, $at);
                break;
            case BuildOperationKind::Advance:
                $this->advance($facts, $date, $at);
                break;
            case BuildOperationKind::Bank:
                $rate = $facts->optionalDecimal('rate');
                if (null !== $rate) {
                    $this->rate($rate, $date, $at.'.rate');
                }
                $this->move($facts->text('bank'), $facts->money('amount'), $at.'.amount');
                break;
            case BuildOperationKind::Transfer:
                $this->move($facts->text('from'), $facts->money('amount')->negated(), $at.'.amount');
                $this->move($facts->text('to'), $facts->money('amount'), $at.'.amount');
                break;
            case BuildOperationKind::AssetDisposal:
                $asset = $this->assets[$facts->text('asset')] ?? null;
                if (null === $asset || $asset['disposed'] || $asset['inService'] > $date) {
                    $this->fault(BuildRefusalCode::AssetNotInService, $at.'.asset', \sprintf('L’immobilisation %s n’est pas en service le %s%s.', $facts->text('asset'), $date->format('d/m/Y'), null !== $asset && $asset['disposed'] ? ' : elle est déjà cédée' : ''), 'Une cession porte sur une immobilisation mise en service avant elle, et une seule fois.');
                }
                $this->assets[$facts->text('asset')]['disposed'] = true;
                break;
            case BuildOperationKind::Loan:
                $this->afterExercise($facts->date('first_due_on'), $at.'.first_due_on', 'La première échéance de l’emprunt');
                $this->move($facts->text('bank'), $facts->money('capital'), $at.'.capital');
                break;
            case BuildOperationKind::Capital:
                $this->move($facts->text('bank'), $facts->optionalMoney('paid_up') ?? $facts->money('amount'), $at.'.amount');
                break;
            case BuildOperationKind::Allocation:
                $this->allocation($facts, $at);
                break;
            case BuildOperationKind::BadDebt:
                $this->badDebt($facts, $at);
                break;
            case BuildOperationKind::TaxNotice:
                if ($facts->date('due') < $date) {
                    $this->fault(BuildRefusalCode::PeriodReversed, $at.'.due', \sprintf('L’échéance (%s) précède l’avis (%s).', $facts->date('due')->format('d/m/Y'), $date->format('d/m/Y')), 'Date l’opération du jour de l’avis et `due` de son échéance, au plus tôt ce jour-là.');
                }
                $this->afterExercise($facts->date('due'), $at.'.due', 'L’échéance de l’avis');
                $this->move($facts->text('bank'), $facts->money('amount')->negated(), $at.'.amount');
                break;
            case BuildOperationKind::StockCount:
                foreach ($facts->records('counts') as $j => $count) {
                    $article = $count->text('article');
                    if (!isset($this->stock[$article])) {
                        $this->fault(BuildRefusalCode::DoorStock, $at.'.counts['.$j.'].article', \sprintf('L’article %s n’est pas suivi en stock : un inventaire ne le compte pas.', $article), 'Ne compte que les articles suivis en stock (`stock_tracked` de leur fiche).');
                    }
                    $this->stock[$article] = $count->decimal('quantity');
                }
                break;
            case BuildOperationKind::Entry:
                $this->entry($facts, $at);
                break;
            case BuildOperationKind::DividendsPaid:
                // Always refused; last, since fault() never returns.
                $this->fault(BuildRefusalCode::NotComputed, $at, 'Peyra ne calcule pas encore le versement des dividendes : les prélèvements à la source (prélèvement forfaitaire non libératoire, prélèvements sociaux) n’ont pas de valeur réglementaire dans Peyra, et les associés ne sont pas dans le format.', 'Retire cette opération ; les dividendes votés restent dus au 457000.');
        }
    }

    private function purchase(BuildOperation $operation, string $at, BuildRehearsal $rehearsal): void
    {
        $facts = $operation->facts;
        $kind = $operation->kind;
        $supplier = $facts->text('supplier');
        $category = $facts->optionalText('vat_category');
        $country = $this->thirdParties[$supplier]['country'] ?? 'FR';
        $eu = $this->euStates($operation->date);
        if (null === $category && 'FR' !== $country) {
            $this->fault(BuildRefusalCode::VatCategory, $at.'.vat_category', \sprintf('Le fournisseur %s est établi hors de France (%s) : la TVA de sa facture n’est pas française.', $supplier, $country), 'Donne `vat_category` : `intracommunity` pour un fournisseur de l’Union, `import` pour un bien venu d’ailleurs, `reverse_charge` pour un service autoliquidé.');
        }
        if ('intracommunity' === $category && ('FR' === $country || !\in_array($country, $eu, true))) {
            $this->fault(BuildRefusalCode::VatCategory, $at.'.vat_category', \sprintf('Une acquisition intracommunautaire vient d’un autre État de l’Union ; le fournisseur %s est en %s.', $supplier, $country), 'Garde `intracommunity` aux fournisseurs d’un autre État membre (`country` de leur fiche).');
        }
        if ('import' === $category && \in_array($country, $eu, true)) {
            $this->fault(BuildRefusalCode::VatCategory, $at.'.vat_category', \sprintf('Une importation vient de hors de l’Union ; le fournisseur %s est en %s.', $supplier, $country), 'Garde `import` aux fournisseurs hors de l’Union européenne.');
        }
        $class = BuildOperationKind::Asset === $kind ? '2' : '6';
        if (BuildOperationKind::Asset === $kind && null !== $category) {
            $this->fault(BuildRefusalCode::VatCategory, $at.'.vat_category', 'L’acquisition d’une immobilisation s’écrit avec sa TVA déductible française : Peyra n’y autoliquide rien.', 'Retire `vat_category` ; une immobilisation venue de l’étranger s’achète par une opération `purchase` et une écriture.');
        }
        foreach ($facts->records('lines') as $j => $line) {
            $account = $line->optionalText('account');
            if (null !== $account) {
                $this->accountClass($account, [$class], $at.'.lines['.$j.'].account', '2' === $class ? 'L’achat d’une immobilisation va à un compte de classe 2.' : 'Un achat va à un compte de charge, de classe 6 ; une immobilisation est une opération `asset`.');
                if (BuildOperationKind::Asset === $kind && $account !== $facts->record('asset')->text('account')) {
                    $this->fault(BuildRefusalCode::AccountClass, $at.'.lines['.$j.'].account', \sprintf('La ligne va au compte %s, la fiche au compte %s : Peyra porte le coût entier au compte de la fiche.', $account, $facts->record('asset')->text('account')), 'Écris le compte de la fiche (`asset.account`) sur chaque ligne.');
                }
            }
            $rate = $line->decimal('rate');
            $this->rate($rate, $operation->date, $at.'.lines['.$j.'].rate');
            if (null !== $category && $rate->isZero()) {
                $this->fault(BuildRefusalCode::VatCategory, $at.'.lines['.$j.'].rate', 'Une TVA autoliquidée se calcule au taux français : le taux de la ligne ne peut pas être 0.', 'Écris le taux français de ce bien ou de ce service ; Peyra déclare et déduit la TVA autoliquidée.');
            }
            $article = $line->optionalText('article');
            if (null !== $article && isset($this->stock[$article])) {
                $this->stock[$article] = BuildOperationKind::PurchaseCredit === $kind ? $this->stock[$article]->minus($line->decimal('quantity')) : $this->stock[$article]->plus($line->decimal('quantity'));
                $this->stockAbove($article, $at.'.lines['.$j.'].quantity');
            }
        }

        $invoice = $rehearsal->checkInvoice($facts, $operation->date, BuildOperationKind::PurchaseCredit === $kind, $this->articles, $at);
        $printed = InvoiceCalculator::print($invoice, $invoice->dueDate);
        $total = $printed->totalIncludingTax;
        if (null !== $category) {
            $total = $printed->totalExcludingTax;
        }
        if (BuildOperationKind::PurchaseCredit === $kind) {
            $key = $supplier.'|'.$facts->text('credits');
            $left = ($this->dues[$key]['due'] ?? Money::zero())->minus($total);
            if ($left->isNegative()) {
                $this->fault(BuildRefusalCode::BeyondDue, $at.'.credits', \sprintf('L’avoir (%s TTC) dépasse ce qui reste dû sur la facture %s.', FrenchFormat::amountInEuros($total), $facts->text('credits')), 'Un avoir ne crédite pas plus que la facture qu’il réduit, réglements déduits.');
            }
            $this->dues[$key]['due'] = $left;
        } else {
            $this->dues[$supplier.'|'.$facts->text('number')] = ['due' => $total, 'receivable' => false, 'rates' => null === $category ? array_values(array_unique(array_map(static fn ($vat): string => $vat->rate, $printed->vatLines))) : null];
        }
        if (BuildOperationKind::Asset === $kind) {
            $asset = $facts->record('asset');
            $raw = $asset->raw() + ['acquired_on' => $operation->date->format('Y-m-d'), 'price' => (string) $printed->totalExcludingTax->toDecimal(), 'supplier' => $supplier, 'document' => $facts->text('number')];
            $values = $rehearsal->checkFixedAsset(DemoFixedAssetFile::fromArray(['fixed_assets' => [$raw]], 'operations')->drafts[0], $at.'.asset');
            $this->assets[$values->code] = ['inService' => $values->inServiceOn, 'disposed' => false];
        }
        if ($this->current) {
            // A VAT self-assessed is not billed: the supplier's pièce is its amount excluding tax.
            $vat = null === $category ? $printed->totalVat : Money::zero();
            $this->pieces[] = ['path' => $at, 'kind' => $kind->value, 'thirdParty' => $supplier, 'number' => $facts->text('number'), 'excludingTax' => $printed->totalExcludingTax, 'vat' => $vat, 'includingTax' => $total];
        }
    }

    private function sale(BuildOperation $operation, string $at): void
    {
        $facts = $operation->facts;
        $customer = $facts->text('customer');
        $foreign = 'FR' !== ($this->thirdParties[$customer]['country'] ?? 'FR');
        $credit = BuildOperationKind::SaleCredit === $operation->kind;
        $lines = [];
        foreach ($facts->records('lines') as $j => $line) {
            $code = $line->text('article');
            $article = $this->articles[$code] ?? null;
            $price = $line->optionalMoney('price') ?? $article['price'] ?? null;
            if (null === $price) {
                $this->fault(BuildRefusalCode::DoorInvoice, $at.'.lines['.$j.'].price', \sprintf('L’article %s n’a pas de prix de vente.', $code), 'Donne le prix unitaire HT de la ligne (`price`), ou un prix à l’article.');
            }
            $rate = $line->optionalDecimal('rate') ?? (null === ($article['rate'] ?? null) ? null : BigDecimal::of($article['rate']));
            if (null === $rate) {
                $this->fault(BuildRefusalCode::VatRateUnknown, $at.'.lines['.$j.'].rate', \sprintf('Ni la ligne ni l’article %s ne donnent de taux de TVA.', $code), 'Donne le taux de la ligne (`rate`), ou un taux à l’article.');
            }
            $this->rate($rate, $operation->date, $at.'.lines['.$j.'].rate');
            if ($foreign && !$rate->isZero()) {
                $this->fault(BuildRefusalCode::VatCategory, $at.'.lines['.$j.'].rate', \sprintf('Le client %s est établi hors de France : une livraison intracommunautaire ou une exportation est exonérée.', $customer), 'Écris `"rate": "0"` sur chaque ligne d’une vente à un client étranger.');
            }
            $lines[] = new SalesLine($code, $article['designation'] ?? $code, $article['unit'] ?? '', $line->decimal('quantity'), $price, $line->optionalDecimal('discount'), VatRate::canonical($rate));
            if (isset($this->stock[$code])) {
                $this->stock[$code] = $credit ? $this->stock[$code]->plus($line->decimal('quantity')) : $this->stock[$code]->minus($line->decimal('quantity'));
                $this->stockAbove($code, $at.'.lines['.$j.'].quantity');
            }
        }
        $totals = SalesComputation::of($lines);
        if ($credit) {
            $key = $facts->text('credits');
            $left = ($this->dues[$key]['due'] ?? Money::zero())->minus($totals->includingTax);
            if ($left->isNegative()) {
                $this->fault(BuildRefusalCode::BeyondDue, $at.'.credits', \sprintf('L’avoir (%s TTC) dépasse ce qui reste dû sur la vente %s.', FrenchFormat::amountInEuros($totals->includingTax), $key), 'Un avoir ne crédite pas plus que la vente qu’il réduit, règlements déduits.');
            }
            $this->dues[$key]['due'] = $left;
        } elseif (null !== $operation->ref) {
            $this->dues[$operation->ref] = ['due' => $totals->includingTax, 'receivable' => true, 'rates' => array_values(array_unique(array_map(static fn (SalesLine $line): string => $line->rate, $lines)))];
        }
        if ($this->current) {
            $this->pieces[] = ['path' => $at, 'kind' => $operation->kind->value, 'thirdParty' => $customer, 'number' => $operation->ref ?? '', 'excludingTax' => $totals->excludingTax, 'vat' => $totals->vat, 'includingTax' => $totals->includingTax];
        }
    }

    private function settlement(BuildRecord $facts, string $at): void
    {
        $third = $facts->text('third_party');
        $total = Money::zero();
        $keys = [];
        $receivable = ThirdPartyKind::Customer === ($this->thirdParties[$third]['kind'] ?? null);
        $rates = [];
        foreach ($facts->texts('invoices') as $j => $invoice) {
            $key = $this->dueKey($third, $invoice);
            if (null === $key || !$this->dues[$key]['due']->isPositive()) {
                $this->fault(BuildRefusalCode::InvoiceSettled, $at.'.invoices['.$j.']', \sprintf('La facture « %s » du tiers %s est déjà soldée.', $invoice, $third), 'Ne règle que ce qui reste dû : retire cette facture du règlement.');
            }
            $keys[] = $key;
            $total = $total->plus($this->dues[$key]['due']);
            $receivable = $this->dues[$key]['receivable'];
            $rates = null === $rates || null === $this->dues[$key]['rates'] ? null : [...$rates, ...$this->dues[$key]['rates']];
        }
        $advances = $facts->has('advances') && $facts->bool('advances');
        $bank = $facts->optionalText('bank');
        if ((null === $bank) !== (null === $facts->optionalText('method')) || (null === $bank && !$advances)) {
            $this->fault(BuildRefusalCode::MissingKey, $at.(null === $bank ? '.bank' : '.method'), 'Un règlement par la banque ou la caisse donne `bank` et `method` ; seule une imputation d’acomptes (`advances`) s’en passe.', 'Donne la banque ou la caisse (`bank`) et le moyen (`method`).');
        }
        $amount = $facts->optionalMoney('amount');
        $discount = $facts->optionalDecimal('discount');
        if (null !== $discount && (null !== $amount || $advances)) {
            $this->fault(BuildRefusalCode::Discount, $at.'.discount', 'Un escompte se calcule sur ce qui reste dû, réglé en une fois : ni avec un montant partiel, ni avec une imputation d’acomptes.', 'Retire `amount` (ou `advances`), ou l’escompte.');
        }

        // The advances imputed first: what the third party advanced, up to what is due, the oldest first.
        $imputed = Money::zero();
        if ($advances) {
            $left = $total;
            $kept = [];
            foreach ($this->advances[$third] ?? [] as $advance) {
                $part = $left->compareTo($advance['amount']) < 0 ? $left : $advance['amount'];
                if ($part->isPositive()) {
                    $imputed = $imputed->plus($part);
                    $left = $left->minus($part);
                    $this->amount($at, 'imputed', $part, $advance['rate'], $receivable ? self::CUSTOMER_ADVANCES : self::SUPPLIER_ADVANCES);
                }
                if ($advance['amount']->compareTo($part) > 0) {
                    $kept[] = ['amount' => $advance['amount']->minus($part), 'rate' => $advance['rate']];
                }
            }
            if ($imputed->isZero()) {
                $this->fault(BuildRefusalCode::NoAdvance, $at.'.advances', \sprintf('Le tiers %s n’a aucun acompte à imputer.', $third), 'Retire `advances` : seuls les acomptes reçus ou versés (opération `advance`, ou 419100 / 409100 de l’ouverture) s’imputent.');
            }
            $this->advances[$third] = $kept;
        }

        $rest = $total->minus($imputed);
        if (null !== $amount && $amount->compareTo($rest) > 0) {
            $this->fault(BuildRefusalCode::BeyondDue, $at.'.amount', \sprintf('Le règlement de %s dépasse ce qui reste dû sur ses factures, %s.', FrenchFormat::amountInEuros($amount), FrenchFormat::amountInEuros($rest)), 'Un règlement partiel est inférieur au reste dû ; pour solder, retire `amount` : Peyra le calcule.');
        }
        $paid = null === $bank ? Money::zero() : ($amount ?? $rest);
        if (null !== $discount) {
            $rate = null !== $rates && 1 === \count(array_unique($rates)) ? $rates[0] : null;
            if (null === $rate) {
                $this->fault(BuildRefusalCode::VatRateUnknown, $at.'.discount', 'Un escompte se ventile au taux de TVA de la facture : Peyra ne le connaît que pour une facture de la construction à un seul taux.', 'Retire l’escompte, ou règle à part chaque facture à un seul taux.');
            }
            $paid = $rest->minus($rest->times($discount->dividedBy(100, 6), RoundingMode::HalfUp));
            $this->amount($at, 'discount', $rest->minus($paid), $rate, null);
        }
        $left = null === $bank ? $imputed : $imputed->plus($amount ?? $rest);
        foreach ($keys as $key) {
            $part = $left->compareTo($this->dues[$key]['due']) < 0 ? $left : $this->dues[$key]['due'];
            $this->dues[$key]['due'] = $this->dues[$key]['due']->minus($part);
            $left = $left->minus($part);
        }
        if (null !== $bank) {
            $this->move($bank, $receivable ? $paid : $paid->negated(), $at.'.bank');
            if ($this->current && $paid->isPositive()) {
                $this->settlements[] = ['path' => $at, 'amount' => $paid];
            }
        }
    }

    /** A day's takings (the Z ticket): in the first till, or by card in the first bank; their totals are a pièce of the preview. */
    private function cashSales(BuildRecord $facts, \DateTimeImmutable $date, string $at): void
    {
        $this->accountClass($facts->text('account'), ['7'], $at.'.account', 'Les recettes de caisse vont à un compte de produit, de classe 7.');
        $total = Money::zero();
        $vat = Money::zero();
        foreach ($facts->records('takings') as $j => $taking) {
            $this->rate($taking->decimal('rate'), $date, $at.'.takings['.$j.'].rate');
            $total = $total->plus($taking->money('amount'));
            $vat = $vat->plus(BankLineEntry::vatIn($taking->money('amount'), VatRate::canonical($taking->decimal('rate'))));
        }
        $cash = 'cash' === $facts->text('method');
        $treasury = $cash ? array_key_first($this->tills) : array_key_first($this->banks);
        if (null === $treasury) {
            $this->fault(BuildRefusalCode::BankUnknown, $at.'.method', $cash ? 'Le dossier n’a pas de caisse : des recettes en espèces y entrent.' : 'Le dossier n’a pas de banque : des recettes par carte y entrent.', $cash ? 'Ouvre une caisse (un journal de caisse sur un compte 53) dans le morceau `societe`, ou écris `"method": "card"`.' : 'Ouvre une banque dans le morceau `societe`.');
        }
        $this->move((string) $treasury, $total, $at.'.takings');
        $this->amount($at, 'takings', $total, null, (string) $treasury);
        if ($this->current) {
            $this->pieces[] = ['path' => $at, 'kind' => BuildOperationKind::CashSales->value, 'thirdParty' => '', 'number' => '', 'excludingTax' => $total->minus($vat), 'vat' => $vat, 'includingTax' => $total];
        }
    }

    /**
     * An advance received or paid: its VAT at the rate given, the normal rate otherwise - goods and services alike, as the
     * sales screen holds it (CGI art. 269-2-a, DECISIONS 2.3b); `nature` only names the operation.
     */
    private function advance(BuildRecord $facts, \DateTimeImmutable $date, string $at): void
    {
        $third = $facts->text('third_party');
        $customer = ThirdPartyKind::Customer === ($this->thirdParties[$third]['kind'] ?? null);
        $given = $facts->optionalDecimal('rate');
        $rate = null === $given ? $this->normalRateAt($date) : VatRate::canonical($given);
        if (null !== $given) {
            $this->rate($given, $date, $at.'.rate');
        }
        if (null === $rate) {
            $this->fault(BuildRefusalCode::VatRateUnknown, $at.'.rate', \sprintf('Peyra n’a pas le taux normal de TVA au %s.', $date->format('d/m/Y')), 'Donne le taux de l’opération (`rate`).');
        }
        $amount = $facts->money('amount');
        $this->move($facts->text('bank'), $customer ? $amount : $amount->negated(), $at.'.amount');
        $this->advances[$third][] = ['amount' => $amount, 'rate' => $rate];
        $this->amount($at, 'advance', $amount, $rate, $customer ? self::CUSTOMER_ADVANCES : self::SUPPLIER_ADVANCES);
    }

    /** A bad debt: what is left due on a customer's invoice, at its rate (the invoice's single rate, or `rate` for one of the opening). */
    private function badDebt(BuildRecord $facts, string $at): void
    {
        $key = $this->dueKey(null, $facts->text('invoice'));
        if (null === $key || !$this->dues[$key]['due']->isPositive() || !$this->dues[$key]['receivable']) {
            $this->fault(BuildRefusalCode::InvoiceSettled, $at.'.invoice', \sprintf('La facture « %s » est déjà soldée.', $facts->text('invoice')), 'Une créance irrécouvrable porte sur une facture de vente dont il reste un montant dû.');
        }
        $given = $facts->optionalDecimal('rate');
        $rates = $this->dues[$key]['rates'];
        $rate = null !== $given ? VatRate::canonical($given) : (null !== $rates && 1 === \count($rates) ? $rates[0] : null);
        if (null === $rate || (null !== $given && null !== $rates && [$rate] !== $rates)) {
            $this->fault(BuildRefusalCode::VatRateUnknown, $at.'.rate', null === $rates ? 'Peyra ne connaît pas le taux de TVA d’une facture de l’ouverture.' : 'La TVA reversée se ventile au taux de la facture : Peyra le prend d’une vente à un seul taux.', null === $rates ? 'Donne le taux de la facture (`rate`).' : 'Retire `rate` : il est celui de la vente.');
        }
        $this->amount($at, 'written_off', $this->dues[$key]['due'], $rate, null);
        $this->dues[$key]['due'] = Money::zero();
    }

    /**
     * The allocation of the previous exercise's result, once: the parts given, the rest to the retained earnings (or the
     * retained earnings given, the parts and it then adding up to the result); a loss goes to the retained earnings whole.
     */
    private function allocation(BuildRecord $facts, string $at): void
    {
        $result = $this->result;
        $parts = [
            '106100' => $facts->optionalMoney('legal_reserve') ?? Money::zero(),
            '106800' => $facts->optionalMoney('other_reserves') ?? Money::zero(),
            '457000' => $facts->optionalMoney('dividends') ?? Money::zero(),
        ];
        $shared = Money::sum(array_values($parts));
        $retained = $facts->optionalMoney('retained_earnings') ?? $result->minus($shared);
        if ($this->allocated) {
            $this->fault(BuildRefusalCode::Allocation, $at, 'Le résultat de l’exercice précédent est déjà affecté.', 'Une assemblée affecte le résultat une fois : retire cette opération.');
        }
        if ($result->isZero()) {
            $this->fault(BuildRefusalCode::Allocation, $at, 'Le résultat de l’exercice précédent est nul : il n’y a rien à affecter.', 'Retire cette opération.');
        }
        if (!$shared->plus($retained)->equals($result)) {
            $this->fault(BuildRefusalCode::Allocation, $at, \sprintf('L’affectation répartit %s ; le résultat à affecter est de %s.', FrenchFormat::amountInEuros($shared->plus($retained)), FrenchFormat::amountInEuros($result)), 'Retire `retained_earnings` : Peyra porte le reste au report à nouveau.');
        }
        if ($result->isNegative() && !$shared->isZero()) {
            $this->fault(BuildRefusalCode::Allocation, $at, 'Une perte va au report à nouveau : cette opération ne distribue rien et ne dote aucune réserve.', 'Retire `dividends`, `legal_reserve` et `other_reserves`.');
        }
        $allocated = $shared->plus($retained->isPositive() ? $retained : Money::zero());
        $distributable = $result->plus($this->retained);
        if ($allocated->compareTo($distributable) > 0) {
            $this->fault(BuildRefusalCode::Allocation, $at, \sprintf('L’affectation répartit %s ; le bénéfice distribuable est de %s (résultat %s, report à nouveau %s).', FrenchFormat::amountInEuros($allocated), FrenchFormat::amountInEuros($distributable), FrenchFormat::amountInEuros($result), FrenchFormat::amountInEuros($this->retained)), 'Affecte au plus le résultat de l’exercice précédent et le report à nouveau.');
        }
        $this->allocated = true;
        $this->retained = $this->retained->plus($retained);
        $this->amount($at, 'result', $result, null, $result->isNegative() ? '129000' : '120000');
        foreach ($parts as $account => $part) {
            if (!$part->isZero()) {
                $this->amount($at, 'part', $part, null, (string) $account);
            }
        }
        if (!$retained->isZero()) {
            $this->amount($at, 'retained_earnings', $retained, null, $retained->isNegative() && $result->isNegative() ? '119000' : '110000');
        }
    }

    /** An amount of the preview (BuildPreview::$amounts), for the chunk under validation only. */
    /**
     * The corporate tax of N-1 on its `taxable_result` (CorporateTaxCalculator, the SMEs' rate - the build's companies
     * hold their capital), the reference of N's instalments (step 10.8b); none without a taxable result.
     */
    private function previousTax(OpeningChunk $chunk): void
    {
        $taxable = $chunk->previousExercise->optionalMoney('taxable_result');
        if (null === $taxable || null === $this->openStart) {
            return;
        }
        $end = $this->openStart->modify('-1 day');
        $start = $this->openStart->modify('-1 year');
        foreach ($this->closed as [$closedStart, $closedEnd]) {
            $start = $closedEnd == $end ? $closedStart : $start;
        }
        $turnover = Money::zero();
        foreach ($chunk->previousExercise->records('income_statement') as $line) {
            if (str_starts_with($line->text('account'), '70')) {
                $turnover = $turnover->plus($line->optionalMoney('credit') ?? Money::zero())->minus($line->optionalMoney('debit') ?? Money::zero());
            }
        }
        try {
            $rules = CorporateTaxRules::of(($this->references->regulatoryAt)($end));
        } catch (MissingRegulatoryValue) {
            return;
        }
        $tax = CorporateTaxCalculator::compute($rules, CorporateTaxRounding::euros($taxable->cents), CorporateTaxCalculator::months($start, $end), CorporateTaxRounding::euros($turnover->cents), true);
        $this->amount('previous_exercise.taxable_result', 'corporate_tax', Money::cents($tax->tax * 100), null, null);
    }

    private function amount(string $path, string $name, Money $amount, ?string $rate, ?string $account): void
    {
        if ($this->current) {
            $this->amounts[] = ['path' => $path, 'name' => $name, 'amount' => $amount, 'rate' => $rate, 'account' => $account];
        }
    }

    /** The normal VAT rate on that day (`fiscal.vat.rates`), or null when Peyra does not have it. */
    private function normalRateAt(\DateTimeImmutable $day): ?string
    {
        try {
            return VatRate::canonical(($this->references->regulatoryAt)($day)->decimal('fiscal.vat.rates', 'normal'));
        } catch (MissingRegulatoryValue) {
            return null;
        }
    }

    private function entry(BuildRecord $facts, string $at): void
    {
        $debit = Money::zero();
        $credit = Money::zero();
        foreach ($facts->records('lines') as $j => $line) {
            $account = $line->text('account');
            $root = ComputedByPeyra::rootOf($account, ComputedByPeyra::ENTRY_ROOTS);
            if (null !== $root) {
                $this->fault(BuildRefusalCode::EntryComputed, $at.'.lines['.$j.'].account', \sprintf('Peyra calcule ce qui va au compte %s (racine %s) : une écriture diverse n’y touche pas.', $account, $root), 'Passe par la nature d’opération ou le geste de ce compte (format_guide, « Natures d’opération », « Ce que Peyra calcule »).');
            }
            $d = $line->optionalMoney('debit');
            $c = $line->optionalMoney('credit');
            if ((null === $d) === (null === $c)) {
                $this->fault(BuildRefusalCode::EntryUnbalanced, $at.'.lines['.$j.']', 'Une ligne porte un débit ou un crédit, et un seul.', 'Écris `debit` ou `credit` sur chaque ligne, jamais les deux.');
            }
            $debit = $debit->plus($d ?? Money::zero());
            $credit = $credit->plus($c ?? Money::zero());
            if (isset($this->treasury[$account])) {
                $this->move($account, ($d ?? Money::zero())->minus($c ?? Money::zero()), $at.'.lines['.$j.']');
            }
        }
        if (!$debit->equals($credit)) {
            $this->fault(BuildRefusalCode::EntryUnbalanced, $at.'.lines', \sprintf('L’écriture n’est pas équilibrée : %s au débit, %s au crédit.', FrenchFormat::amountInEuros($debit), FrenchFormat::amountInEuros($credit)), 'Une écriture a autant au débit qu’au crédit : corrige ses lignes.');
        }
    }

    /** A movement of a bank or a till; a till never goes below zero. */
    private function move(string $account, Money $amount, string $path): void
    {
        if (!isset($this->treasury[$account])) {
            return;
        }
        $this->treasury[$account] = $this->treasury[$account]->plus($amount);
        if (isset($this->tills[$account]) && $this->treasury[$account]->isNegative()) {
            $this->fault(BuildRefusalCode::CashNegative, $path, \sprintf('La caisse %s passerait à %s.', $account, FrenchFormat::amountInEuros($this->treasury[$account])), 'Une caisse n’est jamais négative : un décaissement suit les encaissements qui le permettent, ou un retrait de la banque (`transfer`).');
        }
    }

    private function stockAbove(string $article, string $path): void
    {
        if ($this->stock[$article]->isNegative()) {
            $this->fault(BuildRefusalCode::StockNegative, $path, \sprintf('Le stock de l’article %s passerait à %s.', $article, (string) $this->stock[$article]), 'Un article suivi en stock ne sort que ce qui est entré : achète-le avant, ou réduis la quantité.');
        }
    }

    /** The key of what is due on an invoice: a purchase or an open invoice of the third party, else a sale's `ref`. */
    private function dueKey(?string $third, string $invoice): ?string
    {
        if (null !== $third && isset($this->dues[$third.'|'.$invoice])) {
            return $third.'|'.$invoice;
        }
        if (isset($this->dues[$invoice])) {
            return $invoice;
        }
        if (null === $third) {
            foreach (array_keys($this->dues) as $key) {
                if (str_ends_with((string) $key, '|'.$invoice)) {
                    return (string) $key;
                }
            }
        }

        return null;
    }

    /** @param list<string> $classes */
    private function accountClass(string $account, array $classes, string $path, string $fix): void
    {
        if (!\in_array($account[0], $classes, true) || str_starts_with($account, '28') || str_starts_with($account, '29')) {
            $this->fault(BuildRefusalCode::AccountClass, $path, \sprintf('Le compte %s n’est pas de classe %s.', $account, implode(' ou ', $classes)), $fix);
        }
    }

    /** A VAT rate in force on the day, or 0. */
    private function rate(BigDecimal $rate, \DateTimeImmutable $day, string $path): void
    {
        $allowed = $this->ratesAt($day);
        if (!\in_array(VatRate::canonical($rate), $allowed, true)) {
            $this->fault(BuildRefusalCode::VatRateUnknown, $path, \sprintf('Le taux de TVA %s %% n’existe pas au %s. Taux permis : %s.', VatRate::canonical($rate), $day->format('d/m/Y'), implode(', ', $allowed)), 'Choisis l’un des taux permis ; pour une ligne sans TVA, écris "0".');
        }
    }

    /** @return list<string> */
    private function ratesAt(\DateTimeImmutable $day): array
    {
        $rates = [];
        try {
            $snapshot = ($this->references->regulatoryAt)($day);
            foreach (self::VAT_RATES as $name) {
                $rates[] = VatRate::canonical($snapshot->decimal('fiscal.vat.rates', $name));
            }
        } catch (MissingRegulatoryValue) {
        }
        $rates[] = '0';

        return $rates;
    }

    /** @return list<string> */
    private function euStates(\DateTimeImmutable $day): array
    {
        try {
            return VatBooks::euCountries(($this->references->regulatoryAt)($day));
        } catch (MissingRegulatoryValue) {
            return [];
        }
    }

    private function afterExercise(\DateTimeImmutable $day, string $path, string $what): void
    {
        if (null !== $this->openEnd && $day > $this->openEnd) {
            $this->fault(BuildRefusalCode::AfterExercise, $path, \sprintf('%s (%s) tombe après la fin de l’exercice, le %s.', $what, $day->format('d/m/Y'), $this->openEnd->format('d/m/Y')), 'Date-la dans l’exercice ou avant : Peyra n’écrit rien au-delà de l’exercice du dossier.');
        }
    }

    /**
     * The accumulated depreciation of a fixed asset at the end of a day, by its plan (FixedAssetPlans' reading).
     *
     * @param list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}> $exercises
     */
    private function cumulAt(FixedAssetValues $values, array $exercises, ?\DateTimeImmutable $day, string $path): Money
    {
        if (null === $day || DepreciationMethod::None === $values->method || DepreciationMethod::Units === $values->method) {
            return Money::zero();
        }
        $coefficient = null;
        if (DepreciationMethod::Declining === $values->method || $values->fiscalDeclining) {
            try {
                $coefficient = DecliningCoefficients::for(($this->references->regulatoryAt)($values->acquiredOn), (int) $values->years);
            } catch (MissingRegulatoryValue) {
                $this->fault(BuildRefusalCode::DoorFixedAsset, $path.'.acquired_on', \sprintf('Peyra n’a pas le coefficient du dégressif en vigueur le %s.', $values->acquiredOn->format('d/m/Y')), 'Choisis le linéaire, ou une acquisition couverte par les valeurs réglementaires de Peyra.');
            }
        }
        $years = max([$values->years ?? 0, ...array_column($values->components, 'years')]);
        $from = min($values->inServiceOn, $values->acquiredOn->modify('first day of this month'));
        $until = max($day, $values->inServiceOn->modify('+'.$years.' years'));
        $windows = ExerciseWindows::cover($exercises, $from, $until);
        $cost = $values->price->plus($values->incidentalCosts);
        if ([] !== $values->components) {
            $plans = [];
            foreach ($values->components as $component) {
                $plans[] = DepreciationPlan::rows(new PlanInput(DepreciationMethod::Linear, Money::cents($component['cost']), Money::zero(), $values->acquiredOn, $values->inServiceOn, $windows, $component['years']));
            }
            $rows = DepreciationPlan::combine($plans);
        } else {
            $rows = DepreciationPlan::rows(new PlanInput($values->method, $cost, $values->residualValue, $values->acquiredOn, $values->inServiceOn, $windows, $values->years, $coefficient, fiscalDeclining: $values->fiscalDeclining));
        }
        $cumul = Money::zero();
        foreach ($rows as $row) {
            if ($row->end <= $day) {
                $cumul = $row->closing;
            }
        }

        return $cumul;
    }

    /** What is left to repay on a loan on a day: its schedule, monthly, the installments due before that day paid. */
    private static function owedAt(BuildRecord $loan, \DateTimeImmutable $released, \DateTimeImmutable $day): Money
    {
        $capital = $loan->money('capital');
        if ($day <= $released) {
            return $capital;
        }
        $schedule = new LoanSchedule(LoanMode::tryFrom($loan->optionalText('mode') ?? '') ?? LoanMode::Annuity, $capital, BigRational::of($loan->decimal('rate'))->dividedBy(12), $loan->int('months'));
        $owed = $capital;
        $first = $loan->date('first_due_on');
        foreach ($schedule->rows as $row) {
            // LoanDates keeps the end of the month: due on 31/07, then 31/08, 30/09…, never drifting to the 1st.
            if (LoanDates::after($first, $row->period - 1) >= $day) {
                break;
            }
            $owed = $row->closing;
        }

        return $owed;
    }

    private function fault(BuildRefusalCode $code, string $path, string $message, string $fix): never
    {
        throw new BuildFault($code, $path, $message, $fix);
    }
}
