<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Plausibility;

use App\Entity\ThirdParty\PaymentTerms;
use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\BuildGestureKind;
use App\Enum\Dossier\BuildOperationKind;
use App\Enum\ThirdParty\PaymentTermKind;
use App\Service\Dossier\Build\Format\BuildDocument;
use App\Service\Dossier\Build\Format\BuildRecord;
use App\Service\Dossier\Build\Format\Chunk\MissionsChunk;
use App\Service\Dossier\Build\Format\Chunk\OperationsChunk;
use App\Service\Dossier\Build\Validation\BuildPreview;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Reads PlausibilityFacts off the chunks of a construction and the previews their validation answered. It sums what
 * Peyra computed (the preview's totals and payslips, by month), reads the scenario and the dates, and pairs each
 * settlement with its invoice; the one amount it derives itself is the excluding-tax total of a till's takings, which
 * no preview carries (a split of an amount including tax at its rate, until the installation of the takings, 10.7,
 * computes it by its door - A-VERIFIER).
 *
 * @phpstan-import-type Target from PlausibilityFacts
 * @phpstan-import-type Ratio from PlausibilityFacts
 * @phpstan-import-type Delay from PlausibilityFacts
 * @phpstan-import-type Dated from PlausibilityFacts
 * @phpstan-import-type Name from PlausibilityFacts
 */
final class PlausibilityReading
{
    /** @var array<string, Money> */
    private array $revenue = [];
    /** @var array<string, Money> */
    private array $purchases = [];
    /** @var array<string, Money> */
    private array $payroll = [];
    /** @var list<string> */
    private array $covered = [];
    /** @var array<string, Target> */
    private array $targets = [];
    /** @var array<string, array<array-key, Money>> */
    private array $cash = [];
    /** @var array<string, Money> */
    private array $overdrafts = [];
    private ?Money $resultTarget = null;
    /** @var list<Ratio> */
    private array $ratios = [];
    /** @var list<Delay> */
    private array $customerDelays = [];
    /** @var list<Delay> */
    private array $supplierDelays = [];
    /** @var list<Dated> */
    private array $operations = [];
    /** @var array<string, int> */
    private array $printed = [];
    private bool $missionsProcessPieces = false;
    /** @var list<string> */
    private array $tracked = [];
    /** @var array<string, true> */
    private array $moved = [];
    private ?Money $openingStock = null;
    /** @var ?array{account: string, debit: Money, credit: Money} */
    private ?array $balancing = null;
    private ?Money $openingTotal = null;
    /** @var list<string> */
    private array $processes = [];
    /** @var ?list<string> */
    private ?array $missionProcesses = null;
    /** @var list<array{path: string, text: string}> */
    private array $statements = [];
    /** @var list<Name> */
    private array $names = [];
    private ?\DateTimeImmutable $dossierDate = null;

    /** @var array<string, array{customer: bool, terms: PaymentTerms}> */
    private array $thirdParties = [];
    /** @var array<string, array{date: \DateTimeImmutable, due: \DateTimeImmutable}> by « third party|number » */
    private array $issued = [];

    /** @param list<array{0: BuildDocument, 1: BuildPreview}> $steps */
    public static function facts(array $steps): PlausibilityFacts
    {
        $reading = new self();
        foreach ($steps as [$document, $preview]) {
            $reading->read($document, $preview);
        }

        return $reading->build();
    }

    private function read(BuildDocument $document, BuildPreview $preview): void
    {
        $record = $document->record;
        foreach ($preview->payslips as $slip) {
            $this->payroll[$slip['month']] = ($this->payroll[$slip['month']] ?? Money::zero())->plus($slip['gross']);
        }
        foreach ($preview->cash as $row) {
            $this->cash[$row['month']][$row['account']] = $row['balance'];
        }
        match ($document->kind) {
            BuildChunkKind::Company => $this->company($record),
            BuildChunkKind::Opening => $this->opening($record, $preview),
            BuildChunkKind::Scenario => $this->scenario($record),
            BuildChunkKind::Operations => $document->chunk instanceof OperationsChunk ? $this->operationsOf($document->chunk, $preview) : null,
            BuildChunkKind::Payroll => $this->hires($record->records('hires'), 'hires'),
            BuildChunkKind::Missions => $document->chunk instanceof MissionsChunk ? $this->missions($document->chunk, $record) : null,
        };
    }

    private function company(BuildRecord $record): void
    {
        $company = $record->record('company');
        $this->dossierDate = $record->date('dossier_date');
        $this->name('company', $company->text('denomination'), 'company.denomination');
        $this->address($company, 'company');
        $this->processes = $record->record('library')->texts('processes');
        foreach ($record->records('banks') as $bank) {
            $overdraft = $bank->optionalMoney('overdraft');
            if (null !== $overdraft) {
                $this->overdrafts[$bank->text('account')] = $overdraft;
            }
        }
        foreach ($record->records('third_parties') as $i => $party) {
            $this->thirdParties[$party->text('code')] = ['customer' => 'customer' === $party->text('kind'), 'terms' => self::termsOf($party->optionalRecord('terms'))];
            $this->name($party->bool('individual') ? 'person' : 'company', $party->text('name'), 'third_parties['.$i.'].name');
            $this->address($party, 'third_parties['.$i.']');
        }
        foreach ($record->records('articles') as $article) {
            if ($article->bool('stock')) {
                $this->tracked[] = $article->text('code');
            }
        }
    }

    private function opening(BuildRecord $record, BuildPreview $preview): void
    {
        foreach ($record->records('open_invoices') as $invoice) {
            $this->issued[$invoice->text('third_party').'|'.$invoice->text('number')] = ['date' => $invoice->date('date'), 'due' => $invoice->date('due')];
        }
        $this->hires($record->records('employees'), 'employees');
        $stock = ($preview->derivedBalance('3') ?? Money::zero())->plus($preview->derivedBalance('39') ?? Money::zero());
        $this->openingStock = $stock;
        $this->balancing = $preview->balancing;
        $debits = Money::zero();
        foreach ($record->record('opening')->records('lines') as $line) {
            $debits = $debits->plus($line->optionalMoney('debit') ?? Money::zero());
        }
        foreach ($preview->derived as $line) {
            $debits = $debits->plus($line['debit']);
        }
        $this->openingTotal = $debits->plus($preview->balancing['debit'] ?? Money::zero());
    }

    private function scenario(BuildRecord $record): void
    {
        foreach ($record->records('targets') as $target) {
            $cash = [];
            foreach ($target->records('cash') as $line) {
                $cash[$line->text('bank')] = $line->money('amount');
            }
            $this->targets[$target->date('month')->format('Y-m')] = ['revenue' => $target->money('revenue'), 'purchases' => $target->money('purchases'), 'payroll' => $target->optionalMoney('payroll'), 'cash' => $cash];
        }
        foreach ($record->records('expected_ratios') as $ratio) {
            $this->ratios[] = ['ratio' => $ratio->text('ratio'), 'min' => $ratio->decimal('min'), 'max' => $ratio->decimal('max')];
        }
        $this->resultTarget = $record->optionalMoney('result_target');
    }

    private function operationsOf(OperationsChunk $chunk, BuildPreview $preview): void
    {
        $label = 'operations '.$chunk->from->format('Y-m');
        $months = self::monthsOf($chunk);
        foreach ($months as $month) {
            if (!\in_array($month, $this->covered, true)) {
                $this->covered[] = $month;
            }
            $this->printed[$month] ??= 0;
        }
        $pieces = [];
        foreach ($preview->pieces as $piece) {
            $pieces[$piece['path']] = $piece;
        }
        $order = array_keys($chunk->operations);
        usort($order, static fn (int $a, int $b): int => [$chunk->operations[$a]->date, $a] <=> [$chunk->operations[$b]->date, $b]);
        $settlements = [];
        foreach ($order as $i) {
            $operation = $chunk->operations[$i];
            $path = 'operations['.$i.']';
            $month = $operation->date->format('Y-m');
            $facts = $operation->facts;
            if (!self::leavesCalendar($operation->kind)) {
                $this->operations[] = ['chunk' => $label, 'path' => $path, 'kind' => $operation->kind->value, 'date' => $operation->date];
            }
            if ($facts->bool('paper')) {
                $this->printed[$month] = ($this->printed[$month] ?? 0) + 1;
            }
            $piece = $pieces[$path] ?? null;
            switch ($operation->kind) {
                case BuildOperationKind::Sale:
                case BuildOperationKind::SaleCredit:
                    $sign = BuildOperationKind::Sale === $operation->kind ? 1 : -1;
                    $this->add($this->revenue, $month, null === $piece ? Money::zero() : ($sign > 0 ? $piece['excludingTax'] : $piece['excludingTax']->negated()));
                    $this->moveArticles($facts);
                    if (null !== $operation->ref && BuildOperationKind::Sale === $operation->kind) {
                        $customer = $facts->text('customer');
                        $this->issued[$customer.'|'.$operation->ref] = ['date' => $operation->date, 'due' => $this->due($customer, $operation->date)];
                    }
                    break;
                case BuildOperationKind::Purchase:
                case BuildOperationKind::PurchaseCredit:
                    $sign = BuildOperationKind::Purchase === $operation->kind ? 1 : -1;
                    $this->add($this->purchases, $month, null === $piece ? Money::zero() : ($sign > 0 ? $piece['excludingTax'] : $piece['excludingTax']->negated()));
                    $this->moveArticles($facts);
                    if (BuildOperationKind::Purchase === $operation->kind) {
                        $supplier = $facts->text('supplier');
                        $this->issued[$supplier.'|'.$facts->text('number')] = ['date' => $operation->date, 'due' => $facts->optionalDate('due') ?? $this->due($supplier, $operation->date)];
                    }
                    break;
                case BuildOperationKind::CashSales:
                    $this->add($this->revenue, $month, self::takingsExcludingTax($facts));
                    break;
                case BuildOperationKind::StockCount:
                    foreach ($facts->records('counts') as $count) {
                        $this->moved[$count->text('article')] = true;
                    }
                    break;
                case BuildOperationKind::Settlement:
                    $settlements[] = $operation;
                    break;
                default:
                    break;
            }
        }
        foreach ($settlements as $operation) {
            $this->settle($operation->facts, $operation->date);
        }
    }

    private function settle(BuildRecord $facts, \DateTimeImmutable $date): void
    {
        $third = $facts->text('third_party');
        $party = $this->thirdParties[$third] ?? null;
        if (null === $party) {
            return;
        }
        foreach ($facts->texts('invoices') as $number) {
            $invoice = $this->issued[$third.'|'.$number] ?? null;
            if (null === $invoice) {
                continue;
            }
            $delay = ['days' => max(0, $this->days($invoice['date'], $date)), 'terms' => max(0, $this->days($invoice['date'], $invoice['due']))];
            if ($party['customer']) {
                $this->customerDelays[] = $delay;
            } else {
                $this->supplierDelays[] = $delay;
            }
        }
    }

    private function days(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $from->setTime(0, 0)->diff($to->setTime(0, 0))->format('%r%a');
    }

    private function due(string $third, \DateTimeImmutable $date): \DateTimeImmutable
    {
        return ($this->thirdParties[$third]['terms'] ?? PaymentTerms::default())->dueDate($date);
    }

    private function moveArticles(BuildRecord $facts): void
    {
        foreach ($facts->records('lines') as $line) {
            $article = $line->optionalText('article');
            if (null !== $article) {
                $this->moved[$article] = true;
            }
        }
    }

    /** @param list<BuildRecord> $employees */
    private function hires(array $employees, string $key): void
    {
        foreach ($employees as $i => $employee) {
            $path = $key.'['.$i.']';
            $this->name('person', $employee->text('first_name').' '.$employee->text('last_name'), $path.'.last_name');
            $this->address($employee, $path);
        }
    }

    private function missions(MissionsChunk $chunk, BuildRecord $record): void
    {
        $this->missionProcesses = [];
        $this->missionsProcessPieces = self::missionProcessesPieces($chunk);
        foreach ($record->records('missions') as $i => $mission) {
            foreach ($mission->texts('activities') as $code) {
                $process = 'P'.substr($code, 1, 1);
                if (!\in_array($process, $this->missionProcesses, true)) {
                    $this->missionProcesses[] = $process;
                }
            }
            $this->statements[] = ['path' => 'missions['.$i.'].statement', 'text' => $mission->text('statement')];
            foreach ($mission->records('tasks') as $j => $task) {
                $this->statements[] = ['path' => 'missions['.$i.'].tasks['.$j.'].instruction', 'text' => $task->text('instruction')];
            }
        }
    }

    private function build(): PlausibilityFacts
    {
        sort($this->covered);
        $days = 0;
        foreach ($this->covered as $month) {
            $days += (int) (new \DateTimeImmutable($month.'-01'))->format('t');
        }
        $last = [] === $this->covered ? null : end($this->covered);
        $complete = null !== $last && null !== $this->dossierDate && $last >= $this->dossierDate->format('Y-m');

        return new PlausibilityFacts(
            revenue: $this->revenue,
            purchases: $this->purchases,
            payroll: $this->payroll,
            coveredMonths: $this->covered,
            targets: $this->targets,
            cash: $this->cash,
            overdrafts: $this->overdrafts,
            resultTarget: $this->resultTarget,
            expectedRatios: $this->ratios,
            customerDelays: $this->customerDelays,
            supplierDelays: $this->supplierDelays,
            operations: $this->operations,
            printed: $this->printed,
            missionsProcessPieces: $this->missionsProcessPieces,
            complete: $complete,
            trackedArticles: $this->tracked,
            movedArticles: array_keys($this->moved),
            openingStock: $this->openingStock,
            coveredDays: $days,
            balancing: $this->balancing,
            openingTotal: $this->openingTotal,
            processes: $this->processes,
            missionProcesses: $this->missionProcesses,
            statements: $this->statements,
            names: $this->names,
        );
    }

    /** @param array<string, Money> $into */
    private function add(array &$into, string $month, Money $amount): void
    {
        $into[$month] = ($into[$month] ?? Money::zero())->plus($amount);
    }

    private function name(string $kind, string $value, string $path): void
    {
        $this->names[] = ['kind' => $kind, 'value' => $value, 'path' => $path];
    }

    private function address(BuildRecord $record, string $path): void
    {
        $street = $record->optionalText('street');
        if (null === $street) {
            return;
        }
        $this->name('address', trim($street.', '.($record->optionalText('postal_code') ?? '').' '.($record->optionalText('city') ?? ''), ' ,'), $path.'.street');
    }

    /** The payment term a third party's `terms` object says, thirty days from the invoice when it says none. */
    public static function termsOf(?BuildRecord $terms): PaymentTerms
    {
        if (null === $terms) {
            return PaymentTerms::default();
        }
        try {
            return new PaymentTerms(PaymentTermKind::from($terms->text('kind')), $terms->optionalInt('days'), $terms->optionalInt('day'));
        } catch (\InvalidArgumentException|\ValueError) {
            return PaymentTerms::default();
        }
    }

    /** The excluding-tax total of a till's takings, each amount including tax at its rate (a rate of 0 leaves it whole). */
    public static function takingsExcludingTax(BuildRecord $operation): Money
    {
        $total = Money::zero();
        foreach ($operation->records('takings') as $taking) {
            $excluding = $taking->money('amount')->toDecimal()->multipliedBy(100)->dividedBy(BigDecimal::of(100)->plus($taking->decimal('rate')), 2, RoundingMode::HalfUp);
            $total = $total->plus(Money::euros($excluding));
        }

        return $total;
    }

    /** True when the setup or the answer of a mission processes pièces, or one of its tasks checks them. */
    public static function missionProcessesPieces(MissionsChunk $chunk): bool
    {
        foreach ($chunk->missions as $mission) {
            foreach ([...$mission->setup, ...$mission->answer] as $gesture) {
                if (BuildGestureKind::ProcessPieces === $gesture->kind) {
                    return true;
                }
            }
            foreach ($mission->sheet->records('tasks') as $task) {
                if ('pieces' === $task->text('check')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** True for the natures a calendar check leaves out: a till's takings are made on the days the shop is open. */
    public static function leavesCalendar(BuildOperationKind $kind): bool
    {
        return BuildOperationKind::CashSales === $kind;
    }

    /** @return list<string> the months a chunk `operations` covers, from its first to its last day */
    public static function monthsOf(OperationsChunk $chunk): array
    {
        $months = [];
        for ($day = $chunk->from->modify('first day of this month'); $day <= $chunk->to; $day = $day->modify('first day of next month')) {
            $months[] = $day->format('Y-m');
        }

        return $months;
    }
}
