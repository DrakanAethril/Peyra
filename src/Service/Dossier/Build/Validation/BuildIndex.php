<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Accounting\Chart\ReferenceChart;
use App\Service\Accounting\Subscription\SubscriptionSchedule;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;

/**
 * What the chunks of a construction declare, read in their order (BuildValidator's « state of the construction »,
 * conception § 17.4.1): the exercises and the dossier's date, the codes each nature names (third parties, articles,
 * accounts added, journals, banks, employees, fixed assets, loans, missions), the operations' `ref`s and the invoices'
 * numbers, how far the months have come, and the counts the construction's limits read (§ 17.7.7).
 *
 * Absorbing a chunk claims its codes: a code already claimed - earlier in the construction or earlier in the same
 * chunk - is refused (`ref.duplicate`) at its path. The accepted chunks claim theirs without a fault; the chunk under
 * validation is absorbed into a copy, which family 3 then reads.
 *
 * Sets keyed by codes are `array<array-key, …>`: a numeric code (an account, a matricule) becomes an integer key, which
 * `isset()` finds all the same.
 */
final class BuildIndex
{
    /** @var list<BuildChunkKind> */
    public array $kinds = [];
    public ?\DateTimeImmutable $openStart = null;
    public ?\DateTimeImmutable $openEnd = null;
    public ?\DateTimeImmutable $dossierDate = null;
    public bool $hasPayroll = false;
    public ?string $agreement = null;
    /** @var array<string, true> the dossier's own rubriques (`payroll.items`), by code */
    public array $payrollItems = [];
    public ?\DateTimeImmutable $operationsTo = null;
    public ?\DateTimeImmutable $payrollTo = null;
    /** The scenario's `end_state.unreconciled_from`: the statements reconciled before that day */
    public ?\DateTimeImmutable $unreconciledFrom = null;

    /** @var array<array-key, true> the accounts of the dossier: its reference chart's and those `chart` adds */
    public array $accounts = [];
    /** @var array<array-key, true> the accounts `chart` adds */
    public array $added = [];
    /** @var array<array-key, string> journal code => type */
    public array $journals = [];
    /** @var array<array-key, true> the banks' accounts */
    public array $banks = [];
    /** @var array<array-key, true> the banks' accounts and the cash journals' counterparts */
    public array $treasury = [];
    /** @var array<array-key, array{kind: string, country: ?string}> */
    public array $thirdParties = [];
    /** @var array<array-key, true> */
    public array $articles = [];
    /** @var array<array-key, array<array-key, true>> axis code => its sections */
    public array $axes = [];
    /** @var array<array-key, true> */
    public array $employees = [];
    /** @var array<array-key, true> */
    public array $assets = [];
    /** @var array<array-key, true> */
    public array $loans = [];
    /** @var array<array-key, array{kind: string, thirdParty: ?string}> `ref` => the operation it names */
    public array $refs = [];
    /** @var array<array-key, true> « supplier|number » of every purchase */
    public array $purchases = [];
    /** @var array<array-key, true> « third party|number » of every invoice open at the opening */
    public array $openInvoices = [];
    /** @var array<string, true> the invoices the subscriptions generate, « supplier|document » */
    public array $subscriptionInvoices = [];
    /** @var array<array-key, true> */
    public array $missions = [];

    public int $operationCount = 0;
    public int $printed = 0;
    /** The copy a prolonged construction starts from (conception § 17.5.7), whose company and opening stand for its own. */
    public ?BuildBase $base = null;

    /**
     * The index of the chunks a construction accepted.
     *
     * @param list<BuildDocument> $accepted
     */
    public static function of(array $accepted, BuildReferences $references): self
    {
        $index = new self();
        if (null !== $references->base) {
            $index->prolong($references->base, $references);
        }
        foreach ($accepted as $document) {
            $index->absorb($document, $references);
        }

        return $index;
    }

    public function has(BuildChunkKind $kind): bool
    {
        return \in_array($kind, $this->kinds, true);
    }

    /** The last day of a month the payroll covers: the dossier's date when it ends a month, else the previous month's end. */
    public function payrollEnd(): ?\DateTimeImmutable
    {
        if (null === $this->dossierDate) {
            return null;
        }
        $end = $this->dossierDate->modify('last day of this month');

        return $end == $this->dossierDate ? $end : $this->dossierDate->modify('last day of previous month');
    }

    /** Whether every month up to the dossier's date has its operations, and its payroll when the dossier has some. */
    public function monthsDone(): bool
    {
        $payrollEnd = $this->payrollEnd();
        $operationsDone = null !== $this->operationsTo && $this->operationsTo == $this->dossierDate;
        $payrollDone = !$this->hasPayroll || null === $payrollEnd || $payrollEnd < $this->openStart || (null !== $this->payrollTo && $this->payrollTo >= $payrollEnd);

        return $operationsDone && $payrollDone;
    }

    public function absorb(BuildDocument $document, BuildReferences $references): void
    {
        $record = $document->record;
        match ($document->kind) {
            BuildChunkKind::Company => $this->company($record, $references),
            BuildChunkKind::Opening => $this->opening($record),
            BuildChunkKind::Scenario => $this->scenario($record),
            BuildChunkKind::Operations => $this->operations($record),
            BuildChunkKind::Payroll => $this->payroll($record),
            BuildChunkKind::Missions => $this->missions($record),
        };
        $this->kinds[] = $document->kind;
    }

    /**
     * What the copy declares, as if its company and its opening had been received: its codes claimed, its months done
     * up to its date, which the scenario then moves (`dossier_date`).
     */
    private function prolong(BuildBase $base, BuildReferences $references): void
    {
        $this->base = $base;
        $this->company($base->company->record, $references);
        $this->kinds = [BuildChunkKind::Company, BuildChunkKind::Opening];
        $this->dossierDate = $base->date;
        $this->operationsTo = $base->date;
        $this->payrollTo = $base->payrollTo;
        $this->hasPayroll = $base->hasPayroll();
        $this->agreement = $base->payroll['agreement'] ?? null;
        foreach ($base->payroll['items'] ?? [] as $item) {
            $this->payrollItems[$item['draft']->code] = true;
        }
        foreach ($base->employees as $drafts) {
            $this->employees[($drafts[0] ?? throw new \LogicException('An employee has a hire.'))->registrationNumber] = true;
        }
        foreach ($base->assets as $code => $asset) {
            $this->assets[$code] = true;
        }
        foreach ($base->loans as $loan) {
            $this->loans[$loan->text('code')] = true;
        }
        foreach ($base->dues as $key => $due) {
            $this->openInvoices[$key] = true;
        }
        foreach ($base->purchases as $key) {
            $this->purchases[$key] = true;
        }
        foreach ($base->subscriptions as $subscription) {
            foreach (SubscriptionSchedule::occurrences($subscription['first'], $subscription['day'], $subscription['count'], $subscription['pattern']) as $occurrence) {
                $this->subscriptionInvoices[$subscription['supplier'].'|'.$occurrence['document']] = true;
            }
        }
    }

    /** The scenario's end state; in a prolongation, the date it moves the dossier to. */
    private function scenario(BuildRecord $record): void
    {
        $this->unreconciledFrom = $record->optionalRecord('end_state')?->optionalDate('unreconciled_from');
        if (null !== $this->base) {
            $this->dossierDate = $record->optionalDate('dossier_date') ?? $this->dossierDate;
        }
    }

    private function company(BuildRecord $record, BuildReferences $references): void
    {
        foreach ($record->records('exercises') as $exercise) {
            if (!$exercise->bool('closed')) {
                $this->openStart = $exercise->date('start');
                $this->openEnd = $exercise->date('end');
            }
        }
        $this->dossierDate = $record->date('dossier_date');
        $this->accounts = null === $this->openStart ? [] : $references->accountsFor($this->openStart);
        foreach ($record->records('chart') as $i => $account) {
            $number = $account->text('number');
            // 310000, 370000, 530000 and 580000 came to the reference copy at step 10.Q: a `chart` written before still
            // names them, and is read as renaming them (the installation changes an account already there).
            $renamed = !isset($this->added[$number]) && ReferenceChart::isDirectTwoDigit($number);
            if (isset($this->accounts[$number]) && !$renamed) {
                throw self::duplicate('chart['.$i.'].number', \sprintf('Le compte %s est déjà dans le plan de référence ou dans `chart`.', $number), 'N’ajoute à `chart` que les comptes que le plan de référence n’a pas (reference_get, `chart`).');
            }
            $this->accounts[$number] = true;
            $this->added[$number] = true;
        }
        foreach ($record->records('journals') as $i => $journal) {
            self::claim($this->journals, $journal->text('code'), $journal->text('type'), 'journals['.$i.'].code', 'journal');
            if ('cash' === $journal->text('type') && null !== $journal->optionalText('counterpart')) {
                $this->treasury[$journal->text('counterpart')] = true;
            }
        }
        foreach ($record->records('banks') as $i => $bank) {
            self::claim($this->banks, $bank->text('account'), true, 'banks['.$i.'].account', 'banque');
            $this->treasury[$bank->text('account')] = true;
        }
        foreach ($record->records('third_parties') as $i => $thirdParty) {
            self::claim($this->thirdParties, $thirdParty->text('code'), ['kind' => $thirdParty->text('kind'), 'country' => $thirdParty->optionalText('country')], 'third_parties['.$i.'].code', 'tiers');
        }
        foreach ($record->records('articles') as $i => $article) {
            self::claim($this->articles, $article->text('code'), true, 'articles['.$i.'].code', 'article');
        }
        foreach ($record->optionalRecord('analytics')?->records('axes') ?? [] as $i => $axis) {
            $sections = [];
            foreach ($axis->records('sections') as $j => $section) {
                self::claim($sections, $section->text('code'), true, 'analytics.axes['.$i.'].sections['.$j.'].code', 'section de l’axe');
            }
            self::claim($this->axes, $axis->text('code'), $sections, 'analytics.axes['.$i.'].code', 'axe analytique');
        }
    }

    private function opening(BuildRecord $record): void
    {
        $payroll = $record->optionalRecord('payroll');
        $this->hasPayroll = null !== $payroll;
        $this->agreement = $payroll?->optionalText('agreement');
        foreach ($payroll?->records('items') ?? [] as $item) {
            $this->payrollItems[$item->text('code')] = true;
        }
        foreach ($record->records('fixed_assets') as $i => $asset) {
            self::claim($this->assets, $asset->text('code'), true, 'fixed_assets['.$i.'].code', 'immobilisation');
        }
        foreach ($record->records('loans') as $i => $loan) {
            self::claim($this->loans, $loan->text('code'), true, 'loans['.$i.'].code', 'emprunt');
        }
        foreach ($record->records('open_invoices') as $i => $invoice) {
            self::claim($this->openInvoices, $invoice->text('third_party').'|'.$invoice->text('number'), true, 'open_invoices['.$i.'].number', 'facture ouverte de ce tiers');
        }
        foreach ($record->records('employees') as $i => $employee) {
            self::claim($this->employees, $employee->text('number'), true, 'employees['.$i.'].number', 'salarié');
        }
        foreach ($record->records('subscriptions') as $subscription) {
            foreach (SubscriptionSchedule::occurrences($subscription->date('first_month'), $subscription->int('day'), $subscription->int('occurrences'), $subscription->text('pattern')) as $occurrence) {
                $this->subscriptionInvoices[$subscription->text('supplier').'|'.$occurrence['document']] = true;
            }
        }
    }

    private function operations(BuildRecord $record): void
    {
        $this->operationsTo = $record->record('period')->date('to');
        foreach ($record->records('operations') as $i => $operation) {
            $at = 'operations['.$i.']';
            $kind = BuildOperationKind::from($operation->text('kind'));
            ++$this->operationCount;
            $ref = $operation->optionalText('ref');
            if (null !== $ref) {
                $third = $operation->optionalText('supplier') ?? $operation->optionalText('customer') ?? $operation->optionalText('third_party');
                self::claim($this->refs, $ref, ['kind' => $kind->value, 'thirdParty' => $third], $at.'.ref', 'opération (`ref`)');
            }
            switch ($kind) {
                case BuildOperationKind::Purchase:
                case BuildOperationKind::PurchaseCredit:
                case BuildOperationKind::Asset:
                    self::claim($this->purchases, $operation->text('supplier').'|'.$operation->text('number'), true, $at.'.number', 'facture de ce fournisseur');
                    if ($operation->bool('paper')) {
                        ++$this->printed;
                    }
                    if (BuildOperationKind::Asset === $kind) {
                        self::claim($this->assets, $operation->record('asset')->text('code'), true, $at.'.asset.code', 'immobilisation');
                    }
                    break;
                case BuildOperationKind::Sale:
                case BuildOperationKind::SaleCredit:
                    ++$this->printed;
                    break;
                case BuildOperationKind::Loan:
                    self::claim($this->loans, $operation->text('code'), true, $at.'.code', 'emprunt');
                    break;
                default:
                    break;
            }
        }
    }

    private function payroll(BuildRecord $record): void
    {
        $this->payrollTo = $record->record('period')->date('to');
        foreach ($record->records('hires') as $i => $hire) {
            self::claim($this->employees, $hire->text('number'), true, 'hires['.$i.'].number', 'salarié');
        }
    }

    private function missions(BuildRecord $record): void
    {
        foreach ($record->records('missions') as $i => $mission) {
            self::claim($this->missions, $mission->text('key'), true, 'missions['.$i.'].key', 'mission');
        }
    }

    /**
     * @template T
     *
     * @param array<array-key, T> $set
     * @param T                   $value
     */
    private static function claim(array &$set, string $code, mixed $value, string $path, string $what): void
    {
        if (isset($set[$code])) {
            throw self::duplicate($path, \sprintf('« %s » est déjà le code d’un autre élément : %s.', $code, $what), 'Chaque code est unique dans la construction : choisis-en un autre.');
        }
        $set[$code] = $value;
    }

    private static function duplicate(string $path, string $message, string $fix): BuildFault
    {
        return new BuildFault(BuildRefusalCode::Duplicate, $path, $message, $fix);
    }
}
