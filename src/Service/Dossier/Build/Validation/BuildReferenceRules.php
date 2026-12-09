<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Validation;

use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\Dossier\BuildRefusalCode;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildFault;
use App\Service\Dossier\Build\Format\BuildRecord;

/**
 * Family 3 of the validator (conception § 17.4.2): every code a chunk names exists - third party, article, account of
 * the reference chart or added in `chart`, journal, bank, employee, fixed asset, level of the agreement, activity of
 * the référentiel, rubrique of the standard plan de paie, an operation's `ref`, an invoice's number. Uniqueness is
 * BuildIndex's, which has absorbed the chunk before this family reads it: a code the chunk declares is known to the
 * rest of the same chunk. Pure.
 */
final class BuildReferenceRules
{
    public static function check(BuildDocument $document, BuildIndex $index, BuildReferences $references): void
    {
        $record = $document->record;
        $rules = new self($index, $references);
        match ($document->kind) {
            BuildChunkKind::Company => $rules->company($record),
            BuildChunkKind::Opening => $rules->opening($record),
            BuildChunkKind::Scenario => $rules->scenario($record),
            BuildChunkKind::Operations => $rules->operations($record),
            BuildChunkKind::Payroll => $rules->payroll($record),
            BuildChunkKind::Missions => $rules->missions($record),
        };
    }

    private function __construct(private readonly BuildIndex $index, private readonly BuildReferences $references)
    {
    }

    private function company(BuildRecord $record): void
    {
        foreach ($record->records('journals') as $i => $journal) {
            $this->optionalAccount($journal->optionalText('counterpart'), 'journals['.$i.'].counterpart');
        }
        foreach ($record->records('banks') as $i => $bank) {
            $this->account($bank->text('account'), 'banks['.$i.'].account');
            $this->journal($bank->text('journal'), 'banks['.$i.'].journal');
        }
        foreach ($record->optionalRecord('analytics')?->records('accounts') ?? [] as $i => $account) {
            $this->account($account->text('account'), 'analytics.accounts['.$i.'].account');
        }
        foreach ($record->records('third_parties') as $i => $thirdParty) {
            $this->optionalAccount($thirdParty->optionalText('account'), 'third_parties['.$i.'].account');
        }
        foreach ($record->records('articles') as $i => $article) {
            $this->optionalAccount($article->optionalText('account'), 'articles['.$i.'].account');
        }
    }

    private function opening(BuildRecord $record): void
    {
        foreach ($record->record('previous_exercise')->records('income_statement') as $i => $line) {
            $this->account($line->text('account'), 'previous_exercise.income_statement['.$i.'].account');
        }
        foreach ($record->records('fixed_assets') as $i => $asset) {
            $at = 'fixed_assets['.$i.']';
            $this->account($asset->text('account'), $at.'.account');
            $this->optionalAccount($asset->optionalText('depreciation_account'), $at.'.depreciation_account');
            $this->optionalThirdParty($asset->optionalText('supplier'), $at.'.supplier');
        }
        foreach ($record->records('loans') as $i => $loan) {
            $this->optionalAccount($loan->optionalText('account'), 'loans['.$i.'].account');
            $this->bank($loan->text('bank'), 'loans['.$i.'].bank');
        }
        foreach ($record->records('stock') as $i => $line) {
            $this->article($line->text('article'), 'stock['.$i.'].article');
            $this->optionalAccount($line->optionalText('account'), 'stock['.$i.'].account');
        }
        foreach ($record->records('open_invoices') as $i => $invoice) {
            $this->thirdParty($invoice->text('third_party'), 'open_invoices['.$i.'].third_party');
        }
        foreach ($record->records('subscriptions') as $i => $subscription) {
            $this->thirdParty($subscription->text('supplier'), 'subscriptions['.$i.'].supplier');
            $this->account($subscription->text('account'), 'subscriptions['.$i.'].account');
            $this->journalOfType('purchases', 'subscriptions['.$i.']', 'Un abonnement s’installe avec son modèle d’écriture, dans le journal des achats');
        }
        foreach ($record->optionalRecord('payroll')?->records('bodies') ?? [] as $i => $body) {
            $account = $body->optionalText('account');
            if (null !== $account && !str_starts_with($account, '437')) {
                throw new BuildFault(BuildRefusalCode::AccountUnknown, 'payroll.bodies['.$i.'].account', \sprintf('Le compte %s n’est pas un sous-compte de 437, « Autres organismes sociaux ».', $account), 'Écris un sous-compte de 437 (`"437100"`), ou omets le compte : Peyra en ouvre un.');
            }
            $this->optionalAccount($account, 'payroll.bodies['.$i.'].account');
        }
        $employees = $this->index->employees;
        foreach ($record->records('employees') as $i => $employee) {
            $this->employeeTerms($employee, 'employees['.$i.']');
        }
        foreach ($record->records('payroll_months') as $i => $month) {
            $this->payrollMonth($month, 'payroll_months['.$i.']', $employees);
        }
        $opening = $record->record('opening');
        $this->journalOfType('opening', 'opening', 'La balance d’ouverture s’installe en écriture d’à-nouveaux');
        foreach ($opening->records('lines') as $i => $line) {
            $this->account($line->text('account'), 'opening.lines['.$i.'].account');
            $this->optionalThirdParty($line->optionalText('third_party'), 'opening.lines['.$i.'].third_party');
        }
        $this->account($opening->text('balancing_account'), 'opening.balancing_account');
    }

    private function scenario(BuildRecord $record): void
    {
        foreach ($record->records('targets') as $i => $target) {
            foreach ($target->records('cash') as $j => $cash) {
                $this->treasury($cash->text('bank'), 'targets['.$i.'].cash['.$j.'].bank');
            }
        }
        $settings = $record->record('settings');
        foreach (['vat', 'salaries', 'contributions', 'corporate_tax'] as $key) {
            $setting = $settings->optionalRecord($key);
            if (null !== $setting) {
                $this->bank($setting->text('bank'), 'settings.'.$key.'.bank');
            }
        }
    }

    private function operations(BuildRecord $record): void
    {
        foreach ($record->records('operations') as $i => $operation) {
            $this->operation($operation, 'operations['.$i.']');
        }
    }

    private function operation(BuildRecord $operation, string $at): void
    {
        $kind = BuildOperationKind::from($operation->text('kind'));
        switch ($kind) {
            case BuildOperationKind::Purchase:
            case BuildOperationKind::PurchaseCredit:
            case BuildOperationKind::Asset:
                $supplier = $operation->text('supplier');
                $this->thirdParty($supplier, $at.'.supplier');
                foreach ($operation->records('lines') as $j => $line) {
                    $this->optionalArticle($line->optionalText('article'), $at.'.lines['.$j.'].article');
                    $this->optionalAccount($line->optionalText('account'), $at.'.lines['.$j.'].account');
                }
                if (BuildOperationKind::PurchaseCredit === $kind && !isset($this->index->purchases[$supplier.'|'.$operation->text('credits')])) {
                    throw self::invoice($at.'.credits', \sprintf('Aucune facture « %s » du fournisseur %s n’est dans la construction.', $operation->text('credits'), $supplier), 'Un avoir d’achat désigne par `credits` le numéro d’un achat du même fournisseur.');
                }
                if (BuildOperationKind::Asset === $kind) {
                    $asset = $operation->record('asset');
                    $this->account($asset->text('account'), $at.'.asset.account');
                    $this->optionalAccount($asset->optionalText('depreciation_account'), $at.'.asset.depreciation_account');
                }
                break;
            case BuildOperationKind::Sale:
            case BuildOperationKind::SaleCredit:
                $this->thirdParty($operation->text('customer'), $at.'.customer');
                foreach ($operation->records('lines') as $j => $line) {
                    $this->article($line->text('article'), $at.'.lines['.$j.'].article');
                }
                if (BuildOperationKind::SaleCredit === $kind) {
                    $credits = $operation->text('credits');
                    if (!\in_array($this->index->refs[$credits]['kind'] ?? null, [BuildOperationKind::Sale->value], true)) {
                        throw self::invoice($at.'.credits', \sprintf('« %s » n’est la `ref` d’aucune vente de la construction.', $credits), 'Un avoir de vente désigne par `credits` la `ref` de la vente qu’il annule.');
                    }
                }
                break;
            case BuildOperationKind::CashSales:
                $this->account($operation->text('account'), $at.'.account');
                break;
            case BuildOperationKind::Settlement:
                $third = $operation->text('third_party');
                $this->thirdParty($third, $at.'.third_party');
                $bank = $operation->optionalText('bank');
                if (null !== $bank) {
                    $this->treasury($bank, $at.'.bank');
                }
                foreach ($operation->texts('invoices') as $j => $invoice) {
                    if (!$this->isInvoiceOf($third, $invoice)) {
                        throw self::invoice($at.'.invoices['.$j.']', \sprintf('« %s » n’est ni un achat ni la `ref` d’une vente du tiers %s, ni une de ses factures ouvertes ou d’abonnement.', $invoice, $third), 'Un règlement désigne le numéro d’un achat du fournisseur, la `ref` d’une vente au client, le numéro d’une facture ouverte de l’ouverture ou celui d’une échéance d’abonnement (`pattern`).');
                    }
                }
                break;
            case BuildOperationKind::Advance:
                $this->thirdParty($operation->text('third_party'), $at.'.third_party');
                $this->bank($operation->text('bank'), $at.'.bank');
                break;
            case BuildOperationKind::Bank:
                $this->bank($operation->text('bank'), $at.'.bank');
                $this->account($operation->text('account'), $at.'.account');
                break;
            case BuildOperationKind::Transfer:
                $this->treasury($operation->text('from'), $at.'.from');
                $this->treasury($operation->text('to'), $at.'.to');
                break;
            case BuildOperationKind::AssetDisposal:
                if (!isset($this->index->assets[$operation->text('asset')])) {
                    throw new BuildFault(BuildRefusalCode::AssetUnknown, $at.'.asset', \sprintf('Aucune immobilisation « %s » dans la construction.', $operation->text('asset')), 'Cède une immobilisation de l’ouverture (`fixed_assets`) ou d’une opération `asset`, par son code.');
                }
                $this->optionalThirdParty($operation->optionalText('buyer'), $at.'.buyer');
                break;
            case BuildOperationKind::Loan:
                $this->optionalAccount($operation->optionalText('account'), $at.'.account');
                $this->bank($operation->text('bank'), $at.'.bank');
                break;
            case BuildOperationKind::Capital:
            case BuildOperationKind::DividendsPaid:
            case BuildOperationKind::TaxNotice:
                $this->bank($operation->text('bank'), $at.'.bank');
                break;
            case BuildOperationKind::BadDebt:
                $invoice = $operation->text('invoice');
                if (BuildOperationKind::Sale->value !== ($this->index->refs[$invoice]['kind'] ?? null) && !$this->isOpenInvoice($invoice)) {
                    throw self::invoice($at.'.invoice', \sprintf('« %s » n’est ni la `ref` d’une vente ni une facture ouverte de l’ouverture.', $invoice), 'Désigne la créance par la `ref` de la vente, ou par le numéro de la facture ouverte.');
                }
                break;
            case BuildOperationKind::StockCount:
                foreach ($operation->records('counts') as $j => $count) {
                    $this->article($count->text('article'), $at.'.counts['.$j.'].article');
                }
                break;
            case BuildOperationKind::Entry:
                $this->journal($operation->text('journal'), $at.'.journal');
                foreach ($operation->records('lines') as $j => $line) {
                    $this->account($line->text('account'), $at.'.lines['.$j.'].account');
                    $this->optionalThirdParty($line->optionalText('third_party'), $at.'.lines['.$j.'].third_party');
                }
                break;
            case BuildOperationKind::Allocation:
                break;
        }
    }

    private function payroll(BuildRecord $record): void
    {
        foreach ($record->records('hires') as $i => $hire) {
            $this->employeeTerms($hire, 'hires['.$i.']');
        }
        foreach ($record->records('terms') as $i => $terms) {
            $this->employee($terms->text('number'), 'terms['.$i.'].number', $this->index->employees);
            $this->optionalLevel($terms->optionalText('level'), 'terms['.$i.'].level');
        }
        foreach ($record->records('exits') as $i => $exit) {
            $this->employee($exit->text('number'), 'exits['.$i.'].number', $this->index->employees);
        }
        foreach ($record->records('months') as $i => $month) {
            $this->payrollMonth($month, 'months['.$i.']', $this->index->employees);
        }
    }

    private function missions(BuildRecord $record): void
    {
        foreach ($record->records('missions') as $i => $mission) {
            $at = 'missions['.$i.']';
            foreach ($mission->texts('activities') as $j => $activity) {
                if (!\in_array($activity, $this->references->activities, true)) {
                    throw new BuildFault(BuildRefusalCode::ActivityUnknown, $at.'.activities['.$j.']', \sprintf('« %s » n’est pas une activité du référentiel du BTS CG.', $activity), 'Écris le code d’une activité du référentiel (`A1.2`) ; reference_get, `referential`, les donne.');
                }
            }
            $pieces = [];
            foreach ($mission->records('pieces') as $j => $piece) {
                $this->thirdParty($piece->text('supplier'), $at.'.pieces['.$j.'].supplier');
                $pieces[$piece->text('supplier').'|'.$piece->text('number')] = true;
            }
            $employees = $this->index->employees;
            foreach (['setup', 'answer'] as $key) {
                foreach ($mission->records($key) as $j => $gesture) {
                    $this->gesture($gesture, $at.'.'.$key.'['.$j.']', $pieces, $employees);
                }
            }
        }
    }

    /**
     * @param array<array-key, true> $pieces    « supplier|number » of the mission's pieces
     * @param array<array-key, true> $employees the employees at this point of the mission, its hires added
     */
    private function gesture(BuildRecord $gesture, string $at, array $pieces, array &$employees): void
    {
        switch (BuildGestureKind::from($gesture->text('gesture'))) {
            case BuildGestureKind::ProcessPieces:
                foreach ($gesture->records('pieces') as $k => $piece) {
                    $supplier = $piece->text('supplier');
                    $this->thirdParty($supplier, $at.'.pieces['.$k.'].supplier');
                    $key = $supplier.'|'.$piece->text('number');
                    // A purchase of the construction is posted by its operation: only the mission's pièces are left to process.
                    if (!isset($pieces[$key])) {
                        throw self::invoice($at.'.pieces['.$k.'].number', \sprintf('Aucune pièce « %s » du fournisseur %s dans la mission%s.', $piece->text('number'), $supplier, isset($this->index->purchases[$key]) ? ' : cet achat de la construction est déjà enregistré par son opération' : ''), 'Désigne une pièce de la mission (`pieces`), par son fournisseur et son numéro.');
                    }
                    foreach ($piece->texts('accounts') as $l => $account) {
                        $this->account($account, $at.'.pieces['.$k.'].accounts['.$l.']');
                    }
                }
                break;
            case BuildGestureKind::Inventory:
                foreach ($gesture->records('accruals') as $k => $accrual) {
                    $this->account($accrual->text('account'), $at.'.accruals['.$k.'].account');
                    $this->optionalAccount($accrual->optionalText('counterpart'), $at.'.accruals['.$k.'].counterpart');
                    $this->optionalThirdParty($accrual->optionalText('third_party'), $at.'.accruals['.$k.'].third_party');
                }
                foreach ($gesture->records('stocks') as $k => $stock) {
                    $this->account($stock->text('account'), $at.'.stocks['.$k.'].account');
                }
                foreach ($gesture->records('receivables') as $k => $receivable) {
                    $this->thirdParty($receivable->text('third_party'), $at.'.receivables['.$k.'].third_party');
                }
                break;
            case BuildGestureKind::Hire:
                $number = $gesture->text('number');
                if (isset($employees[$number])) {
                    throw new BuildFault(BuildRefusalCode::Duplicate, $at.'.number', \sprintf('« %s » est déjà le matricule d’un salarié.', $number), 'Chaque code est unique dans la construction : choisis-en un autre.');
                }
                $this->employeeTerms($gesture, $at);
                $employees[$number] = true;
                break;
            case BuildGestureKind::Terms:
                $this->employee($gesture->text('number'), $at.'.number', $employees);
                $this->optionalLevel($gesture->optionalText('level'), $at.'.level');
                break;
            case BuildGestureKind::Exit:
                $this->employee($gesture->text('number'), $at.'.number', $employees);
                break;
            case BuildGestureKind::PayrollMonth:
                $this->payrollMonth($gesture, $at, $employees);
                break;
            case BuildGestureKind::CostStudy:
                $axis = $gesture->text('axis');
                $sections = $this->index->axes[$axis] ?? throw new BuildFault(BuildRefusalCode::AnalyticsUnknown, $at.'.axis', \sprintf('Aucun axe analytique « %s » dans la société.', $axis), 'Désigne un axe de `analytics.axes` du morceau `societe`, par son code.');
                foreach ($gesture->records('centres') as $k => $centre) {
                    if (!isset($sections[$centre->text('section')])) {
                        throw new BuildFault(BuildRefusalCode::AnalyticsUnknown, $at.'.centres['.$k.'].section', \sprintf('L’axe %s n’a pas de section « %s ».', $axis, $centre->text('section')), 'Désigne une section de cet axe, par son code.');
                    }
                }
                foreach ($gesture->records('products') as $k => $product) {
                    $this->article($product->text('article'), $at.'.products['.$k.'].article');
                }
                break;
            case BuildGestureKind::Vat:
            case BuildGestureKind::Dotations:
            case BuildGestureKind::CorporateTax:
            case BuildGestureKind::Validate:
            case BuildGestureKind::Close:
            case BuildGestureKind::Queries:
                break;
        }
    }

    /** An employee's own terms: each level a level of the dossier's agreement. */
    private function employeeTerms(BuildRecord $employee, string $at): void
    {
        foreach ($employee->records('terms') as $j => $terms) {
            $this->optionalLevel($terms->optionalText('level'), $at.'.terms['.$j.'].level');
        }
    }

    /**
     * A month of pay: each card an employee's, each rubrique the standard plan's, each proposed payslip an employee's.
     *
     * @param array<array-key, true> $employees
     */
    private function payrollMonth(BuildRecord $month, string $at, array $employees): void
    {
        // A table's keys are read back as integers when they are numeric (« 3000 »): each is cast to its text.
        foreach ($month->table('elements') as $number => $card) {
            $number = (string) $number;
            $here = $at.'.elements.'.$number;
            $this->employee($number, $here, $employees);
            if (!$card instanceof BuildRecord) {
                continue;
            }
            foreach (['quantity', 'amount', 'rate'] as $key) {
                foreach (array_keys($card->table($key)) as $code) {
                    $this->rubrique((string) $code, $here.'.'.$key.'.'.$code);
                }
            }
            foreach ($card->texts('removed') as $k => $code) {
                $this->rubrique($code, $here.'.removed['.$k.']');
            }
        }
        foreach ($month->texts('propose') as $k => $number) {
            $this->employee($number, $at.'.propose['.$k.']', $employees);
        }
    }

    private function isInvoiceOf(string $thirdParty, string $invoice): bool
    {
        $ref = $this->index->refs[$invoice] ?? null;

        return isset($this->index->purchases[$thirdParty.'|'.$invoice])
            || isset($this->index->openInvoices[$thirdParty.'|'.$invoice])
            || isset($this->index->subscriptionInvoices[$thirdParty.'|'.$invoice])
            || (null !== $ref && $ref['thirdParty'] === $thirdParty && \in_array($ref['kind'], [BuildOperationKind::Sale->value, BuildOperationKind::SaleCredit->value], true));
    }

    private function isOpenInvoice(string $number): bool
    {
        foreach (array_keys($this->index->openInvoices) as $key) {
            if (str_ends_with((string) $key, '|'.$number)) {
                return true;
            }
        }

        return false;
    }

    private function account(string $number, string $path): void
    {
        if (!isset($this->index->accounts[$number])) {
            throw new BuildFault(BuildRefusalCode::AccountUnknown, $path, \sprintf('Le compte %s n’est ni dans le plan de référence du dossier ni ajouté par `chart`.', $number), 'Prends un compte du plan (reference_get, `chart`) ou de `chart` ; un compte nouveau s’ajoute à `chart` du morceau `societe` (dossier_rewind pour y revenir).');
        }
    }

    private function optionalAccount(?string $number, string $path): void
    {
        if (null !== $number) {
            $this->account($number, $path);
        }
    }

    private function journal(string $code, string $path): void
    {
        if (!isset($this->index->journals[$code])) {
            throw new BuildFault(BuildRefusalCode::JournalUnknown, $path, \sprintf('Aucun journal « %s » dans la société.', $code), 'Désigne un journal de `journals`, par son code.');
        }
    }

    /** A journal of that type in the company, which the installation writes in. */
    private function journalOfType(string $type, string $path, string $what): void
    {
        if (!\in_array($type, $this->index->journals, true)) {
            throw new BuildFault(BuildRefusalCode::JournalUnknown, $path, \sprintf('%s : la société n’a pas de journal de type « %s ».', $what, $type), \sprintf('Ajoute un journal de type `%s` à `journals` du morceau `societe` (dossier_rewind pour y revenir).', $type));
        }
    }

    private function bank(string $account, string $path): void
    {
        if (!isset($this->index->banks[$account])) {
            throw new BuildFault(BuildRefusalCode::BankUnknown, $path, \sprintf('Le compte %s n’est pas celui d’une banque de la société.', $account), 'Désigne une banque de `banks` par son compte (`"512100"`).');
        }
    }

    private function treasury(string $account, string $path): void
    {
        if (!isset($this->index->treasury[$account])) {
            throw new BuildFault(BuildRefusalCode::BankUnknown, $path, \sprintf('Le compte %s n’est ni une banque ni la caisse d’un journal de caisse.', $account), 'Désigne une banque de `banks`, ou la contrepartie d’un journal de caisse.');
        }
    }

    private function thirdParty(string $code, string $path): void
    {
        if (!isset($this->index->thirdParties[$code])) {
            throw new BuildFault(BuildRefusalCode::ThirdPartyUnknown, $path, \sprintf('Aucun tiers « %s » dans la société.', $code), 'Désigne un tiers de `third_parties`, par son code.');
        }
    }

    private function optionalThirdParty(?string $code, string $path): void
    {
        if (null !== $code) {
            $this->thirdParty($code, $path);
        }
    }

    private function article(string $code, string $path): void
    {
        if (!isset($this->index->articles[$code])) {
            throw new BuildFault(BuildRefusalCode::ArticleUnknown, $path, \sprintf('Aucun article « %s » dans la société.', $code), 'Désigne un article de `articles`, par son code.');
        }
    }

    private function optionalArticle(?string $code, string $path): void
    {
        if (null !== $code) {
            $this->article($code, $path);
        }
    }

    /** @param array<array-key, true> $employees */
    private function employee(string $number, string $path, array $employees): void
    {
        if (!isset($employees[$number])) {
            throw new BuildFault(BuildRefusalCode::EmployeeUnknown, $path, \sprintf('Aucun salarié de matricule « %s ».', $number), 'Désigne un salarié de l’ouverture (`employees`) ou d’une embauche (`hires`), par son matricule.');
        }
    }

    private function optionalLevel(?string $level, string $path): void
    {
        if (null === $level) {
            return;
        }
        $agreement = $this->index->agreement;
        if (null === $agreement) {
            throw new BuildFault(BuildRefusalCode::LevelUnknown, $path, \sprintf('Le niveau « %s » ne se lit dans aucune convention : le dossier n’en a pas (`payroll.agreement`).', $level), 'Omets `level`, ou donne au dossier une convention du catalogue.');
        }
        $levels = $this->references->agreements[$agreement] ?? [];
        if (!\in_array($level, $levels, true)) {
            throw new BuildFault(BuildRefusalCode::LevelUnknown, $path, \sprintf('« %s » n’est pas un niveau de la convention %s.', $level, $agreement), \sprintf('Niveaux de cette convention : %s.', implode(', ', $levels)));
        }
    }

    private function rubrique(string $code, string $path): void
    {
        if (!\in_array($code, $this->references->payrollItems, true) && !isset($this->index->payrollItems[$code])) {
            throw new BuildFault(BuildRefusalCode::PayrollItemUnknown, $path, \sprintf('« %s » n’est pas une rubrique du plan de paie standard ni du dossier.', $code), 'Écris le code d’une rubrique du plan (reference_get, `payroll_items`) ou de `payroll.items`.');
        }
    }

    private static function invoice(string $path, string $message, string $fix): BuildFault
    {
        return new BuildFault(BuildRefusalCode::InvoiceUnknown, $path, $message, $fix);
    }
}
