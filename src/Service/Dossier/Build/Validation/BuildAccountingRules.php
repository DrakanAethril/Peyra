<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Accounting\JournalType;
use App\Enum\Assets\DepreciationMethod;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Service\Accounting\Template\VatRate;
use App\Service\Assets\Depreciation\DecliningCoefficients;
use App\Service\Assets\Depreciation\DepreciationPlan;
use App\Service\Assets\Depreciation\ExerciseWindows;
use App\Service\Assets\Depreciation\PlanInput;
use App\Service\Assets\FixedAssetValues;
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
    private const array VAT_RATES = ['normal', 'intermediate', 'reduced', 'super_reduced'];

    private BuildReferences $references;
    private bool $current = false;

    private ?BuildRehearsal $rehearsal = null;
    /** @var list<array{account: string, label: string, credit: Money}> */
    private array $openingDebts = [];
    private ?\DateTimeImmutable $openStart = null;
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
    /** @var array<array-key, array{due: Money, receivable: bool}> what is left to settle, by « third party|number » or `ref` */
    private array $dues = [];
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
        foreach ($references->accepted as $accepted) {
            try {
                $rules->play($accepted, $index);
            } catch (BuildFault) {
                // Accepted under these rules: what it leaves is read up to there.
            }
        }
        $rules->current = true;
        $rules->play($document, $index);

        return new BuildPreview($rules->derived, $rules->balancing, $rules->pieces, $rules->cash, settlements: $rules->settlements);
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
            $this->dues[$invoice->text('third_party').'|'.$invoice->text('number')] = ['due' => $invoice->money('amount'), 'receivable' => $receivable];
            $add($third['collective'] ?? ($receivable ? '411000' : '401000'), \sprintf('%s du %s', $invoice->text('number'), $invoice->date('date')->format('d/m/Y')), $receivable ? $invoice->money('amount') : $invoice->money('amount')->negated(), $invoice->text('third_party'), $invoice->date('due'));
        }

        foreach ($chunk->subscriptions as $i => $subscription) {
            $at = 'subscriptions['.$i.']';
            $rehearsal->checkSubscription($subscription, $at);
            $this->accountClass($subscription->text('account'), ['6'], $at.'.account', 'Un abonnement est une charge : son compte est de classe 6.');
            $this->rate($subscription->decimal('rate'), $subscription->date('first_month'), $at.'.rate');
            $this->afterExercise($subscription->date('first_month'), $at.'.first_month', 'Le premier mois de l’abonnement');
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
                $this->accountClass($facts->text('account'), ['7'], $at.'.account', 'Les recettes de caisse vont à un compte de produit, de classe 7.');
                $total = Money::zero();
                foreach ($facts->records('takings') as $j => $taking) {
                    $this->rate($taking->decimal('rate'), $date, $at.'.takings['.$j.'].rate');
                    $total = $total->plus($taking->money('amount'));
                }
                $till = array_key_first($this->tills);
                if ('cash' === $facts->text('method') && null !== $till) {
                    $this->move((string) $till, $total, $at.'.takings');
                }
                break;
            case BuildOperationKind::Settlement:
                $this->settlement($facts, $at);
                break;
            case BuildOperationKind::Advance:
                $customer = ThirdPartyKind::Customer === ($this->thirdParties[$facts->text('third_party')]['kind'] ?? null);
                $this->move($facts->text('bank'), $customer ? $facts->money('amount') : $facts->money('amount')->negated(), $at.'.amount');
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
                $key = $this->dueKey(null, $facts->text('invoice'));
                if (null === $key || !$this->dues[$key]['due']->isPositive()) {
                    $this->fault(BuildRefusalCode::InvoiceSettled, $at.'.invoice', \sprintf('La facture « %s » est déjà soldée.', $facts->text('invoice')), 'Une créance irrécouvrable porte sur une facture dont il reste un montant dû.');
                }
                $this->dues[$key]['due'] = Money::zero();
                break;
            case BuildOperationKind::TaxNotice:
                $this->move($facts->text('bank'), $facts->money('amount')->negated(), $at.'.amount');
                break;
            case BuildOperationKind::StockCount:
                foreach ($facts->records('counts') as $count) {
                    if (isset($this->stock[$count->text('article')])) {
                        $this->stock[$count->text('article')] = $count->decimal('quantity');
                    }
                }
                break;
            case BuildOperationKind::Entry:
                $this->entry($facts, $at);
                break;
            case BuildOperationKind::DividendsPaid:
                break;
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
        foreach ($facts->records('lines') as $j => $line) {
            $account = $line->optionalText('account');
            if (null !== $account) {
                $this->accountClass($account, [$class], $at.'.lines['.$j.'].account', '2' === $class ? 'L’achat d’une immobilisation va à un compte de classe 2.' : 'Un achat va à un compte de charge, de classe 6 ; une immobilisation est une opération `asset`.');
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
            $this->dues[$supplier.'|'.$facts->text('number')] = ['due' => $total, 'receivable' => false];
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
            $this->dues[$operation->ref] = ['due' => $totals->includingTax, 'receivable' => true];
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
        foreach ($facts->texts('invoices') as $j => $invoice) {
            $key = $this->dueKey($third, $invoice);
            if (null === $key || !$this->dues[$key]['due']->isPositive()) {
                $this->fault(BuildRefusalCode::InvoiceSettled, $at.'.invoices['.$j.']', \sprintf('La facture « %s » du tiers %s est déjà soldée.', $invoice, $third), 'Ne règle que ce qui reste dû : retire cette facture du règlement.');
            }
            $keys[] = $key;
            $total = $total->plus($this->dues[$key]['due']);
            $receivable = $this->dues[$key]['receivable'];
        }
        $amount = $facts->optionalMoney('amount');
        if (null !== $amount && $amount->compareTo($total) > 0) {
            $this->fault(BuildRefusalCode::BeyondDue, $at.'.amount', \sprintf('Le règlement de %s dépasse ce qui reste dû sur ses factures, %s.', FrenchFormat::amountInEuros($amount), FrenchFormat::amountInEuros($total)), 'Un règlement partiel est inférieur au reste dû ; pour solder, retire `amount` : Peyra le calcule.');
        }
        $discount = $facts->optionalDecimal('discount');
        $paid = $amount ?? (null === $discount ? $total : $total->minus($total->times($discount->dividedBy(100, 6), RoundingMode::HalfUp)));
        $left = $amount ?? $total;
        foreach ($keys as $key) {
            $part = $left->compareTo($this->dues[$key]['due']) < 0 ? $left : $this->dues[$key]['due'];
            $this->dues[$key]['due'] = $this->dues[$key]['due']->minus($part);
            $left = $left->minus($part);
        }
        $this->move($facts->text('bank'), $receivable ? $paid : $paid->negated(), $at.'.bank');
        if ($this->current) {
            $this->settlements[] = ['path' => $at, 'amount' => $paid];
        }
    }

    private function allocation(BuildRecord $facts, string $at): void
    {
        $retained = $facts->optionalMoney('retained_earnings') ?? Money::zero();
        $allocated = Money::sum([
            $facts->optionalMoney('dividends') ?? Money::zero(),
            $facts->optionalMoney('legal_reserve') ?? Money::zero(),
            $facts->optionalMoney('other_reserves') ?? Money::zero(),
            $retained->isPositive() ? $retained : Money::zero(),
        ]);
        $distributable = $this->result->plus($this->retained);
        if ($allocated->compareTo($distributable) > 0) {
            $this->fault(BuildRefusalCode::Allocation, $at, \sprintf('L’affectation répartit %s ; le bénéfice distribuable est de %s (résultat %s, report à nouveau %s).', FrenchFormat::amountInEuros($allocated), FrenchFormat::amountInEuros($distributable), FrenchFormat::amountInEuros($this->result), FrenchFormat::amountInEuros($this->retained)), 'Affecte au plus le résultat de l’exercice précédent et le report à nouveau.');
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
