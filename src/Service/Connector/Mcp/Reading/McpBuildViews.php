<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Mission\Mission;
use App\Entity\Sales\SalesDocument;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\ThirdParty\ThirdPartyKind;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Mission\MissionRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Dossier\Build\Construction\DossierBuildHistory;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildIndex;
use App\Service\Dossier\Build\Validation\BuildOrderRules;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Shared\Money;
use App\Service\ThirdParty\Schedule\DueSchedule;

/**
 * What `dossier_get` says of a construction (conception § 17.7.4), view by view: what Peyra computed from the facts the
 * model sent, read from the template through the same readers as the screens - the ledger, the échéancier, the payslips -
 * and from the chunks' previews. Nothing here writes, and nothing of a student's: a construction is its teacher's
 * template, and no student's name or dossier is read (conception § 17.7.2).
 *
 * Every view is an object of at most 30 Ko; a list that can pass it is paged (McpPage).
 */
final readonly class McpBuildViews
{
    /** The views `dossier_get` serves. */
    public const array VIEWS = ['summary', 'month', 'balance', 'third_parties', 'invoice', 'employees', 'payslip', 'missions', 'report', 'check', 'refusals'];

    public function __construct(
        private DossierBuildChunkRepository $chunks,
        private DossierBuildHistory $history,
        private DossierContext $context,
        private LedgerReader $ledger,
        private DueSchedule $schedule,
        private ThirdPartyRepository $thirdParties,
        private EmployeeRepository $employees,
        private PayslipBook $payslips,
        private SalesDocumentRepository $sales,
        private MissionRepository $missions,
        private AnswerKeyStatus $answerKeys,
        private McpLinks $links,
    ) {
    }

    /**
     * @param array{month: ?string, date: ?\DateTimeImmutable, account: string, number: string, page: int} $asked
     *
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    public function view(DossierBuild $build, string $view, array $asked): array
    {
        $template = $build->getTemplate();

        return match ($view) {
            'summary' => $this->summary($build),
            'month' => $this->month($build, $this->month_($asked['month'])),
            'balance' => $this->context->within($template, fn (): array => $this->balance($template, $asked['date'] ?? $template->getDossierDate(), $asked['account'], $asked['page'])),
            'third_parties' => $this->context->within($template, fn (): array => $this->thirdParties($template, $asked['date'] ?? $template->getDossierDate(), $asked['page'])),
            'invoice' => $this->context->within($template, fn (): array => $this->invoice($build, $asked['number'])),
            'employees' => $this->context->within($template, fn (): array => $this->employees($template, $asked['page'])),
            'payslip' => $this->context->within($template, fn (): array => $this->payslip($template, $asked['number'], $this->month_($asked['month']))),
            'missions' => $this->context->within($template, fn (): array => $this->missions($template)),
            'report' => ['report' => $this->history->report($build)->toArray()],
            'check' => ['state' => $build->getState()->value, 'check' => $build->getLastCheck()],
            'refusals' => $this->refusals($build, $asked['page']),
            default => throw new McpToolException(\sprintf('Vue inconnue « %s » : %s.', $view, implode(', ', self::VIEWS))),
        };
    }

    /** @return array<string, mixed> */
    private function summary(DossierBuild $build): array
    {
        $template = $build->getTemplate();
        $chunks = [];
        $assembled = [];
        $installing = null;
        foreach ($this->chunks->findByBuild($build) as $chunk) {
            $chunks[] = $this->chunk($chunk);
            if (DossierBuildChunkState::Installed === $chunk->getState()) {
                $assembled = [...$assembled, ...$chunk->getAssembled()];
            }
            if (DossierBuildChunkState::Installing === $chunk->getState()) {
                $installing = $chunk->getRank();
            }
        }
        sort($assembled);
        $awaited = [];
        if (DossierBuildState::Building === $build->getState() && null === $installing) {
            $references = $this->history->references($build);
            foreach (BuildOrderRules::awaited(BuildIndex::of($references->accepted, $references)) as $kind => $sentence) {
                $awaited[] = ['chunk' => $kind, 'text' => $sentence];
            }
        }

        return [
            'buildId' => $build->getId(),
            'templateId' => $template->getId(),
            'title' => $template->getLibraryTitle(),
            'company' => $template->getName(),
            'state' => $build->getState()->value,
            'stateLabel' => $build->getState()->label(),
            'dossierDate' => $template->getDossierDate()->format('Y-m-d'),
            'prolongs' => null !== $build->getBase(),
            'chunks' => $chunks,
            'monthsAssembled' => array_values(array_unique($assembled)),
            'installing' => null === $installing ? null : ['rank' => $installing, 'retryAfterSeconds' => DossierBuilds::BUSY_SECONDS],
            'awaited' => $awaited,
            'link' => $this->links->template($template),
        ];
    }

    /** @return array<string, mixed> */
    private function chunk(DossierBuildChunk $chunk): array
    {
        $from = $chunk->getPeriodFrom();
        $to = $chunk->getPeriodTo();

        return [
            'rank' => $chunk->getRank(),
            'kind' => $chunk->getKind()->value,
            'period' => null === $from ? null : $from->format('Y-m').(null !== $to && $to->format('Y-m') !== $from->format('Y-m') ? ' à '.$to->format('Y-m') : ''),
            'state' => $chunk->getState()->value,
            'receivedAt' => $chunk->getReceivedAt()->format(\DATE_ATOM),
            'installedAt' => $chunk->getInstalledAt()?->format(\DATE_ATOM),
            'failure' => $chunk->getFailure(),
        ];
    }

    /** @return array<string, mixed> */
    private function month(DossierBuild $build, string $month): array
    {
        $template = $build->getTemplate();
        $facts = $this->history->facts($build);
        $money = static fn (?Money $amount): ?string => null === $amount ? null : McpAmount::text($amount);
        $target = $facts->targets[$month] ?? null;
        $cash = [];
        foreach ($facts->cash[$month] ?? [] as $account => $balance) {
            $cash[] = ['account' => (string) $account, 'balance' => McpAmount::text($balance)];
        }
        $vat = null;
        $from = new \DateTimeImmutable($month.'-01');
        $to = $from->modify('last day of this month');
        if (\in_array($month, $this->assembledMonths($build), true) && $to <= $template->getDossierDate()) {
            $vat = $this->context->within($template, function () use ($template, $from, $to): array {
                $collected = Money::zero();
                $deductible = Money::zero();
                foreach ($this->ledger->trialBalance($template, $from, $to, EntryScope::WithDrafts) as $row) {
                    $number = $row->account->getNumber();
                    if (str_starts_with($number, '4457')) {
                        $collected = $collected->plus($row->totals->credit)->minus($row->totals->debit);
                    } elseif (str_starts_with($number, '4456')) {
                        $deductible = $deductible->plus($row->totals->debit)->minus($row->totals->credit);
                    }
                }

                return ['collected' => McpAmount::text($collected), 'deductible' => McpAmount::text($deductible)];
            });
        }

        return [
            'month' => $month,
            'assembled' => \in_array($month, $this->assembledMonths($build), true),
            'revenue' => $money($facts->revenue[$month] ?? null),
            'purchases' => $money($facts->purchases[$month] ?? null),
            'grossPay' => $money($facts->payroll[$month] ?? null),
            'cashAtMonthEnd' => $cash,
            'cashIsFinal' => $facts->cashIsFinal,
            'vat' => $vat,
            'printedPieces' => $facts->printed[$month] ?? 0,
            'target' => null === $target ? null : [
                'revenue' => McpAmount::text($target['revenue']),
                'purchases' => McpAmount::text($target['purchases']),
                'payroll' => $money($target['payroll']),
                'cash' => array_map(static fn (Money $amount): string => McpAmount::text($amount), $target['cash']),
            ],
            'provisionalResult' => $money($facts->provisionalResult),
            'resultTarget' => $money($facts->resultTarget),
        ];
    }

    /** @return list<string> */
    private function assembledMonths(DossierBuild $build): array
    {
        $months = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            $months = [...$months, ...$chunk->getAssembled()];
        }

        return array_values(array_unique($months));
    }

    /** @return array<string, mixed> */
    private function balance(Dossier $template, \DateTimeImmutable $date, string $prefix, int $page): array
    {
        $start = $this->ledger->exerciseStart($template, $date);
        $rows = [];
        $roots = [];
        foreach ($this->ledger->trialBalance($template, $start, $date, EntryScope::WithDrafts) as $row) {
            $number = $row->account->getNumber();
            if ('' !== $prefix && !str_starts_with($number, $prefix)) {
                continue;
            }
            $rows[] = ['account' => $number, 'label' => $row->account->getLabel(), 'debit' => McpAmount::text($row->totals->debit), 'credit' => McpAmount::text($row->totals->credit), 'balance' => McpAmount::text($row->totals->balance())];
            $root = substr($number, 0, 3);
            $roots[$root] = ($roots[$root] ?? Money::zero())->plus($row->totals->balance());
        }
        $byRoot = [];
        foreach ($roots as $root => $balance) {
            $byRoot[] = ['root' => (string) $root, 'balance' => McpAmount::text($balance)];
        }

        return [
            'date' => $date->format('Y-m-d'),
            'exerciseStart' => $start?->format('Y-m-d'),
            'draftsIncluded' => true,
            // The roots (three digits) say where the money is; `account` narrows the rows to one root or account.
            'roots' => $byRoot,
            ...McpPage::of($rows, $page),
        ];
    }

    /** @return array<string, mixed> */
    private function thirdParties(Dossier $template, \DateTimeImmutable $date, int $page): array
    {
        $start = $this->ledger->openItemsStart($template, $date);
        $totals = $this->ledger->thirdPartyTotals($template, $start, $date, EntryScope::WithDrafts);
        $rows = [];
        foreach ($this->thirdParties->findByDossier($template) as $thirdParty) {
            $balance = $totals[(int) $thirdParty->getId()] ?? null;
            $rows[] = ['code' => $thirdParty->getCode(), 'name' => $thirdParty->getName(), 'kind' => $thirdParty->getKind()->value, 'balance' => null === $balance ? '0.00' : McpAmount::text($balance->balance())];
        }
        $open = [];
        foreach ([ThirdPartyKind::Customer, ThirdPartyKind::Supplier] as $kind) {
            foreach ($this->schedule->read($template, $kind, $date)->items as $item) {
                $entry = $item->line->getEntry();
                $open[] = ['thirdParty' => $item->thirdParty->getCode(), 'kind' => $kind->value, 'document' => $entry->getDocument(), 'dueOn' => $item->dueOn->format('Y-m-d'), 'open' => McpAmount::text($item->open), 'daysLate' => $item->daysLate];
            }
        }
        $paged = McpPage::of($rows, $page);
        $pagedOpen = McpPage::of($open, $page);

        return ['date' => $date->format('Y-m-d'), 'thirdParties' => $paged, 'openItems' => $pagedOpen];
    }

    /** @return array<string, mixed> */
    private function invoice(DossierBuild $build, string $number): array
    {
        if ('' === $number) {
            throw new McpToolException('L’argument « number » est obligatoire : le numéro de la pièce ou de la vente.');
        }
        $pieces = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            $listed = $chunk->getPreview()['pieces'] ?? [];
            foreach (\is_array($listed) ? $listed : [] as $piece) {
                if (\is_array($piece) && ($piece['number'] ?? null) === $number) {
                    $pieces[] = ['chunk' => $chunk->getRank(), ...$piece];
                }
            }
        }
        $document = $this->sales->findOneBy(['number' => $number]);
        $sale = null;
        if ($document instanceof SalesDocument) {
            $totals = $document->getTotals();
            $entry = $document->getEntry();
            $sale = [
                'type' => $document->getType()->value,
                'customer' => $document->getCustomer()->getCode(),
                'date' => $document->getDate()->format('Y-m-d'),
                'lines' => array_map(static fn ($line): array => ['article' => $line->article, 'designation' => $line->designation, 'quantity' => (string) $line->quantity->strippedOfTrailingZeros(), 'unitPrice' => McpAmount::text($line->unitPrice), 'discount' => null === $line->discount ? null : (string) $line->discount->strippedOfTrailingZeros(), 'rate' => $line->rate, 'net' => McpAmount::text($line->net())], $document->getLines()),
                'excludingTax' => McpAmount::text($totals->excludingTax),
                'vat' => McpAmount::text($totals->vat),
                'includingTax' => McpAmount::text($totals->includingTax),
                'entry' => null === $entry ? null : array_map(static fn ($line): array => ['account' => $line->getAccount()->getNumber(), 'label' => $line->getLabel(), 'debit' => McpAmount::text($line->getDebit()), 'credit' => McpAmount::text($line->getCredit())], $entry->getLines()),
            ];
        }
        if ([] === $pieces && null === $sale) {
            throw new McpToolException(\sprintf('Aucune pièce ni vente numérotée « %s » dans cette construction.', $number));
        }

        return ['number' => $number, 'pieces' => $pieces, 'sale' => $sale];
    }

    /**
     * The refusals of `dossier_add` noted on the construction, the most recent first: when, which chunk, the path and
     * the code - never the document nor the message -, and how many per code.
     *
     * @return array<string, mixed>
     */
    private function refusals(DossierBuild $build, int $page): array
    {
        $rows = array_reverse($build->getRefusals());
        $byCode = array_count_values(array_column($rows, 'code'));
        arsort($byCode);

        return ['byCode' => $byCode, ...McpPage::of($rows, $page)];
    }

    /** @return array<string, mixed> */
    private function employees(Dossier $template, int $page): array
    {
        $rows = [];
        foreach ($this->employees->findByDossier($template) as $employee) {
            $rows[] = [
                'number' => $employee->getRegistrationNumber(),
                'name' => $employee->getFullName(),
                'contract' => $employee->getContractType()->value,
                'hiredOn' => $employee->getHiredOn()->format('Y-m-d'),
                'exitOn' => $employee->getExitOn()?->format('Y-m-d'),
            ];
        }

        return McpPage::of($rows, $page);
    }

    /** @return array<string, mixed> */
    private function payslip(Dossier $template, string $number, string $month): array
    {
        if ('' === $number) {
            throw new McpToolException('L’argument « number » est obligatoire : le matricule du salarié.');
        }
        $employee = $this->employees->findOneByNumber($template, $number) ?? throw new McpToolException(\sprintf('Aucun salarié de matricule « %s ».', $number));
        $payslip = $this->payslips->payslipOf($employee, new \DateTimeImmutable($month.'-01')) ?? throw new McpToolException(\sprintf('Pas de bulletin de %s pour %s.', $month, $number));
        $result = $this->payslips->resultOf($payslip);
        $computed = $result['payslip'];
        if (null === $computed) {
            return ['number' => $number, 'month' => $month, 'status' => $payslip->getStatus()->value, 'payslip' => null, 'refusal' => $result['refusal']];
        }
        $totals = $computed->totals;

        return [
            'number' => $number,
            'name' => $employee->getFullName(),
            'month' => $month,
            'status' => $payslip->getStatus()->value,
            'gross' => McpAmount::text($computed->gross),
            'employeeContributions' => McpAmount::text($totals->employeeContributions),
            'employerContributions' => McpAmount::text($totals->employerContributions),
            'netTaxable' => McpAmount::text($totals->netTaxable),
            'netBeforeTax' => McpAmount::text($totals->netBeforeTax),
            'withholdingRate' => (string) $totals->withholdingRate,
            'withholdingTax' => McpAmount::text($totals->withholdingTax),
            'netPay' => McpAmount::text($totals->netPay),
            'employerCost' => McpAmount::text($totals->employerCost),
        ];
    }

    /**
     * The missions of the template, without their answer key: whether one is recorded and nothing of what it holds
     * (AnswerKeyStatus), like every place outside the Corrigé tab.
     *
     * @return array<string, mixed>
     */
    private function missions(Dossier $template): array
    {
        return ['missions' => array_map(fn (Mission $mission): array => [
            'missionId' => $mission->getId(),
            'title' => $mission->getTitle(),
            'activities' => $mission->getActivities(),
            'modules' => $mission->getModules(),
            'tasks' => \count($mission->getTasks()),
            'answerKeyRecorded' => $this->answerKeys->isRecorded($mission),
        ], $this->missions->findByTemplate($template))];
    }

    /** @throws McpToolException */
    private function month_(?string $month): string
    {
        if (null === $month || 1 !== preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new McpToolException('L’argument « month » est obligatoire : un mois « AAAA-MM ».');
        }

        return $month;
    }
}
