<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Entity\Accounting\Account;
use App\Entity\Accounting\Entry;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Company;
use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\CollectiveAgreement;
use App\Entity\Payroll\PayrollBody;
use App\Entity\Payroll\PayrollEstablishment;
use App\Entity\Sales\SalesDocument;
use App\Entity\Sales\SalesSequence;
use App\Entity\Tax\VatSettings;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\AccountOrigin;
use App\Enum\Accounting\JournalType;
use App\Enum\Audit\AuditAction;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Dossier\DossierKind;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Accounting\EntryTemplateRepository;
use App\Repository\Accounting\JournalRepository;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Repository\Payroll\CollectiveAgreementRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Chart\AccountNumber;
use App\Service\Accounting\Chart\ChartInstaller;
use App\Service\Accounting\Chart\ReferenceCharts;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Lettering\Lettering;
use App\Service\Accounting\Lettering\LetteringKey;
use App\Service\Accounting\Lettering\LetteringRefused;
use App\Service\Accounting\Subscription\SubscriptionRun;
use App\Service\Accounting\Subscription\SubscriptionSheet;
use App\Service\Accounting\Template\StandardTemplates;
use App\Service\Accounting\Template\TemplateCall;
use App\Service\Accounting\Template\TemplateFile;
use App\Service\Accounting\Template\TemplateSheet;
use App\Service\Analytics\AnalyticMovements;
use App\Service\Analytics\AnalyticStructure;
use App\Service\Analytics\Budgets\Budgets;
use App\Service\Assets\FixedAssetDisposals;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Assets\FixedAssetSheet;
use App\Service\Audit\AuditTrail;
use App\Service\Banking\BankingRefused;
use App\Service\Banking\Payment\PaymentRequest;
use App\Service\Banking\Payment\Payments;
use App\Service\Banking\Reconciliation\Pointings;
use App\Service\Banking\Rule\BankRules;
use App\Service\Banking\Statement\BankStatements;
use App\Service\Banking\Statement\StatementCsv;
use App\Service\Closing\Inventory\InventoryFieldType;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Document\Documents;
use App\Service\Document\Generator\InvoiceGenerator;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Exercises;
use App\Service\Dossier\Release\DeliveredVersions;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Finance\Analysis\FinancialAnalyses;
use App\Service\Finance\Investment\InvestmentStudies;
use App\Service\Inventory\ArticleSheet;
use App\Service\Inventory\Stock\StockCountLine;
use App\Service\Inventory\Stock\StockCounts;
use App\Service\Inventory\Stock\StockMovements;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Hiring\HiringFormalities;
use App\Service\Payroll\Plan\PayrollPlanInstaller;
use App\Service\Payroll\Settings\PayrollEstablishmentRules;
use App\Service\Sales\SalesDocumentDraft;
use App\Service\Sales\SalesDocuments;
use App\Service\Shared\Money;
use App\Service\Shared\Portal\PortalFault;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlements;
use App\Service\ThirdParty\ThirdPartyRules;
use App\Service\ThirdParty\ThirdPartySheet;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * The demonstration dossier (plan README § 11), built from its source (DossierSource, step 10.1: as a service, the
 * folder DirectorySource reads): installed once as a template of the common library (app:demo:install, in
 * development and in production alike: it is the first template the référents get), which app:dev:dossiers
 * distributes to the development classes. Its denomination and its titles in the library are its source's
 * (`company`, `year`). Grows with each step.
 *
 * from() gives the same installer on another company's source, a case of `fixtures/cases/` (step 9B.1): no branch here
 * knows which company it installs. A part without object for the activity is there and empty (its comment says why): an
 * empty `mission` or `einvoicing` installs none, an empty `year` means the source carries no second template.
 *
 * Each template is one transaction (step 9B.P): nobody sees it before it is complete, and an installation that fails or is
 * cut short leaves no dossier - half filled, it was found by its title and said « déjà installé ».
 *
 * @phpstan-import-type Numbering from DemoSalesFile
 */
final readonly class DemoInstaller
{
    /**
     * Entries drafted, entries validated between two clearings of the entity manager: a flush
     * looks at every entity it manages, and a quarter of entries drafted one flush at a time over
     * a growing unit of work took six times as long (as the FEC import found).
     */
    private const int DRAFT_BATCH = 20;
    private const int VALIDATION_BATCH = 100;

    /** What an empty part holds, by part: those a company may have no use for. An empty part not named here is a fault its reader names. */
    private const array EMPTY_PARTS = [
        'accounts' => ['accounts' => []],
        'analytics' => ['axes' => [], 'keys' => [], 'accounts' => [], 'movements' => [], 'cost_studies' => []],
        'bank' => ['rules' => [], 'statements' => []],
        'budgets' => ['budgets' => []],
        'day_to_day' => ['payments' => [], 'stock_counts' => []],
        'documents' => ['pieces' => []],
        'exercise_2025' => ['entries' => []],
        'financial_analysis' => ['retreatments' => []],
        'fixed_assets' => ['fixed_assets' => []],
        'hiring' => ['declarations' => []],
        'investments' => ['studies' => []],
        'letterings' => ['letterings' => []],
        'sales' => ['articles' => [], 'numbering' => [], 'documents' => []],
        'sql_queries' => ['queries' => []],
        'stock' => ['movements' => []],
        'subscriptions' => ['subscriptions' => []],
        'templates' => ['templates' => []],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DossierRepository $dossiers,
        private Exercises $exercises,
        private AuditTrail $auditTrail,
        private ReferenceCharts $charts,
        private ChartInstaller $chartInstaller,
        private AccountRepository $accounts,
        private DossierContext $context,
        private Ledger $ledger,
        private TemplateSheet $templateSheet,
        private StandardTemplates $standardTemplates,
        private FixedAssetSheet $fixedAssetSheet,
        private FixedAssetDisposals $fixedAssetDisposals,
        private SubscriptionSheet $subscriptionSheet,
        private SubscriptionRun $subscriptionRun,
        private Lettering $lettering,
        private ThirdPartyRepository $thirdParties,
        private PayrollPlanInstaller $payrollPlan,
        private DemoPayroll $payroll,
        private EmployeeExits $employeeExits,
        private EmployeeSheet $employees,
        private EmployeeRepository $employeeRepository,
        private CollectiveAgreementRepository $agreements,
        private HiringFormalities $hiring,
        private EntryRepository $entries,
        private ArticleSheet $articleSheet,
        private SalesDocuments $salesDocuments,
        private StockMovements $stockMovements,
        private BankRules $bankRules,
        private BankStatements $bankStatements,
        private Pointings $pointings,
        private LedgerReader $ledgerReader,
        private JournalRepository $journalRepository,
        private AnalyticStructure $analyticStructure,
        private AnalyticMovements $analyticMovements,
        private AnalyticAxisRepository $analyticAxes,
        private DemoCostStudies $demoCostStudies,
        private Budgets $budgets,
        private FinancialAnalyses $financialAnalyses,
        private InvestmentStudies $investments,
        private InventoryWorks $inventory,
        private CorporateTaxReturns $corporateTax,
        private ExerciseRepository $inventoryExercises,
        private PeriodRepository $periods,
        private SqlDatabaseFile $sqlDatabases,
        private SqlQueries $sqlQueries,
        private AssistanceLevels $assistanceLevels,
        private InvoiceGenerator $invoices,
        private Documents $documents,
        private Payments $payments,
        private StockCounts $stockCounts,
        private PiecePreparation $preparation,
        private FixedAssetPostings $fixedAssetPostings,
        private FixedAssetRepository $fixedAssets,
        private EntryTemplateRepository $entryTemplates,
        private VatReturns $vatReturns,
        private VatFilings $vatFilings,
        private DemoEInvoicing $eInvoicing,
        private DossierEraser $eraser,
        private LockFactory $locks,
        private DeliveredVersions $versions,
        private DossierSource $source,
    ) {
    }

    /** The same installer on another source: a company of its own, its templates apart. */
    public function from(DossierSource $source): self
    {
        return clone($this, ['source' => $source]);
    }

    /**
     * The common library's demonstration template; null when it is already installed. The install
     * clears the entity manager as it goes: entities the caller loaded before are detached after.
     */
    public function installTemplate(string $actor, \DateTimeImmutable $at): ?Dossier
    {
        return $this->once($this->findTemplate(...), $actor, $at, false);
    }

    /**
     * The second template, the whole exercise (review 3.9 of lot 3, `year`): the first quarter's dossier carried
     * to the end of its exercise, before the inventory work; null when it is already installed, or when the source
     * carries none (hasYearTemplate()).
     */
    public function installYearTemplate(string $actor, \DateTimeImmutable $at): ?Dossier
    {
        return $this->hasYearTemplate() ? $this->once($this->findYearTemplate(...), $actor, $at, true) : null;
    }

    /** Whether the source carries a second template (`year` is not empty). */
    public function hasYearTemplate(): bool
    {
        return null !== $this->yearTitle();
    }

    /** Which of the source's templates it is, whatever its version: « demo:first », « trois-rivieres:year ». */
    public function templateKey(bool $year): string
    {
        return $this->source->slug().':'.($year ? 'year' : 'first');
    }

    /** The version this release delivers of the source's templates (DeliveredVersions). */
    public function version(): int
    {
        return $this->versions->of($this->source->slug());
    }

    /** What the source's template is delivered as (Dossier::$deliveredAs, step 12.4): its key, then its version from the second on, « alveole:first:2 » (step 14.3). */
    public function deliveryKey(bool $year): string
    {
        return $this->templateKey($year).($this->version() > 1 ? ':'.$this->version() : '');
    }

    /** Whether the key is that of an earlier version of the same template. A later one - a release taken back - is not. */
    public function isFormerKey(string $key, bool $year): bool
    {
        for ($version = $this->version() - 1; $version > 0; --$version) {
            if ($key === $this->templateKey($year).($version > 1 ? ':'.$version : '')) {
                return true;
            }
        }

        return false;
    }

    /** The common library's template delivered under the present key, whatever its card says since. */
    public function findDelivered(bool $year): ?Dossier
    {
        return $this->dossiers->findOneBy(['deliveredAs' => $this->deliveryKey($year), 'kind' => DossierKind::Template, 'owner' => null], ['id' => 'DESC']);
    }

    /**
     * The template installed again, as the source writes it today, although a former version of it is there
     * (ReleaseVersionInstall): the release deletes that one next (FormerVersionDeletion).
     */
    public function installAgain(bool $year, string $actor, \DateTimeImmutable $at): Dossier
    {
        $lock = $this->locks->createLock('demo-installer');
        $lock->acquire(true);
        try {
            return $this->whole($actor, $at, $year);
        } finally {
            $lock->release();
        }
    }

    /** The title in the library of the template asked for, null when the source has none. */
    public function titleOf(bool $year): ?string
    {
        return $year ? $this->yearTitle() : $this->companyFile()->library['title'];
    }

    /** The date of the template asked for, as the source leaves it: the one its history's first line carries. */
    public function dateOf(bool $year): \DateTimeImmutable
    {
        return $year ? DemoYearFile::fromArray(...$this->part('year'))->dossierDate : $this->companyFile()->dossierDate;
    }

    public function company(): Company
    {
        return $this->companyFile()->company;
    }

    /** The sentence that opens the history of a template it installs: with its date and its author, what tells one for good. */
    public static function firstLine(Company $company): string
    {
        return \sprintf('%s créé (%s)', $company->getName(), DossierKind::Template->label());
    }

    /** The first quarter's template (the common library's dossier of the source's company, under its title). */
    public function findTemplate(): ?Dossier
    {
        return $this->findCommon(false);
    }

    public function findYearTemplate(): ?Dossier
    {
        return $this->findCommon(true);
    }

    /**
     * Every template of the common library this installer made: both, and one an installation that stopped before step
     * 9B.P left half made (it bore the first quarter's title until the year was complete) - the release reset of step 9A.P
     * deletes them all before it installs both again.
     *
     * @return list<Dossier>
     */
    public function findInstalled(): array
    {
        $denomination = $this->companyFile()->company->getDenomination();
        $titles = array_filter([$this->companyFile()->library['title'], $this->yearTitle()], \is_string(...));

        return array_values(array_filter($this->dossiers->findCommonTemplates(), static fn (Dossier $template): bool => $denomination === $template->getCompany()->getDenomination() && \in_array($template->getLibraryTitle(), $titles, true)));
    }

    /** The common library's dossier of the source's company bearing the template's title in the library (`company`, or `year`'s). */
    private function findCommon(bool $year): ?Dossier
    {
        $company = $this->companyFile();
        $title = $year ? $this->yearTitle() : $company->library['title'];
        if (null === $title) {
            return null;
        }
        foreach ($this->dossiers->findCommonTemplates() as $template) {
            if ($company->company->getDenomination() === $template->getCompany()->getDenomination() && $title === $template->getLibraryTitle()) {
                return $template;
            }
        }

        return null;
    }

    private function companyFile(): DemoCompanyFile
    {
        return DemoCompanyFile::fromArray(...$this->part('company'));
    }

    private function yearTitle(): ?string
    {
        return $this->isEmpty('year') ? null : DemoYearFile::fromArray(...$this->part('year'))->library['title'];
    }

    /** Whether the part is there and holds nothing (comments alone). */
    private function isEmpty(string $name): bool
    {
        return null === $this->source->part($name);
    }

    /**
     * A part of the source as its reader's fromArray() takes it: parsed (empty lists when it holds nothing), then named.
     *
     * @return array{mixed, string}
     */
    private function part(string $name): array
    {
        return [$this->source->part($name) ?? self::EMPTY_PARTS[$name] ?? null, $this->source->origin($name)];
    }

    /**
     * whole(), unless the template is there - under a lock: a template being installed by another process (the production
     * container's own installation, one started by hand) is seen by nobody until it is complete, so the second waits for it.
     *
     * @param \Closure(): ?Dossier $find
     */
    private function once(\Closure $find, string $actor, \DateTimeImmutable $at, bool $year): ?Dossier
    {
        $lock = $this->locks->createLock('demo-installer');
        $lock->acquire(true);
        try {
            return null === $find() ? $this->whole($actor, $at, $year) : null;
        } finally {
            $lock->release();
        }
    }

    /** build() in one transaction: a failure takes back every row, then the files already written. */
    private function whole(string $actor, \DateTimeImmutable $at, bool $year): Dossier
    {
        $connection = $this->entityManager->getConnection();
        $level = $connection->getTransactionNestingLevel();
        $dossierId = 0;
        $connection->beginTransaction();
        try {
            $dossier = $this->build($actor, $at, $year, $dossierId);
            $dossier->deliverAs($this->deliveryKey($year));
            $this->entityManager->flush();
            $connection->commit();

            return $dossier;
        } catch (\Throwable $failure) {
            try {
                while ($connection->getTransactionNestingLevel() > $level) {
                    $connection->rollBack();
                }
                $this->entityManager->clear();
                if (0 !== $dossierId) {
                    $this->eraser->deleteFilesOf($dossierId);
                }
            } catch (\Throwable) {
                // The connection or the storage is gone too: the server takes the rows back itself, and what stopped the installation is what is said.
            }
            throw $failure;
        }
    }

    /** @param int $dossierId the dossier's id as soon as it has one, 0 before: for whole() */
    private function build(string $actor, \DateTimeImmutable $at, bool $year, int &$dossierId): Dossier
    {
        $file = DemoCompanyFile::fromArray(...$this->part('company'));
        $chartFile = DemoChartFile::fromArray(...$this->part('accounts'), ...$this->part('journals'));
        $thirdPartyFile = DemoThirdPartyFile::fromArray(...$this->part('third_parties'));
        $entryFile = DemoEntryFile::fromArray(...$this->part('entries'));
        $previousExerciseFile = DemoEntryFile::fromArray(...$this->part('exercise_2025'));
        $templateFile = TemplateFile::fromArray(...$this->part('templates'));
        $fixedAssetFile = DemoFixedAssetFile::fromArray(...$this->part('fixed_assets'));
        $subscriptionFile = DemoSubscriptionFile::fromArray(...$this->part('subscriptions'));
        $letteringFile = DemoLetteringFile::fromArray(...$this->part('letterings'));
        $payrollFile = DemoPayrollFile::fromArray(...$this->part('payroll'));
        $employeeFile = DemoEmployeeFile::fromArray(...$this->part('employees'));
        $hiringFile = DemoHiringFile::fromArray(...$this->part('hiring'));
        $salesFile = DemoSalesFile::fromArray(...$this->part('sales'));
        $stockFile = DemoStockFile::fromArray(...$this->part('stock'));
        $bankFile = DemoBankFile::fromArray(...$this->part('bank'));
        $payslipFile = DemoPayslipFile::fromArray(...$this->part('payslips'));
        $analyticsFile = DemoAnalyticsFile::fromArray(...$this->part('analytics'));
        $budgetFile = DemoBudgetFile::fromArray(...$this->part('budgets'));
        $financialFile = DemoFinancialAnalysisFile::fromArray(...$this->part('financial_analysis'));
        $investmentFile = DemoInvestmentFile::fromArray(...$this->part('investments'));
        $inventoryFile = DemoInventoryFile::fromArray(...$this->part('inventory'));
        if ($year) {
            $yearFile = DemoYearFile::fromArray(...$this->part('year'));
            $inventoryFile = $inventoryFile->with($yearFile->inventory);
            $financialFile = $yearFile->financialAnalysis ?? $financialFile;
        }
        $corporateTaxFile = DemoCorporateTaxFile::fromArray(...$this->part('corporate_tax'));
        $documentFile = DemoDocumentFile::fromArray(...$this->part('documents'));
        $dayToDayFile = DemoDayToDayFile::fromArray(...$this->part('day_to_day'));
        $missionFile = $this->isEmpty('mission') ? null : DemoMissionFile::fromArray(...$this->part('mission'));
        $sqlQueryFile = DemoSqlQueryFile::fromArray(...$this->part('sql_queries'));
        $dossier = new Dossier(DossierKind::Template, $file->company, $file->dossierDate, null, null, $at, null);
        $dossier->notesRegulatoryValuesOf($file->regulatoryAsOf);
        $dossier->describeInLibrary($file->library['title'], $file->library['description'], $file->library['level'], $file->library['processes']);
        $this->entityManager->persist($dossier);
        if ($file->servicesOnDebits) {
            // A company whose services opted for VAT on debits; without the key, no row, hence on receipts.
            $this->entityManager->persist(new VatSettings($dossier, servicesOnDebits: true));
        }
        // An id first: the exercises enter the dossier's context.
        $this->entityManager->flush();
        $dossierId = (int) $dossier->getId();
        $current = null;
        // A closed exercise is opened first and closed once its entries are in (exercise_2025.yaml, review 5.8).
        $toClose = [];
        foreach ($file->exercises as $exercise) {
            $this->exercises->open($dossier, $exercise['code'], $exercise['start'], $exercise['end']);
            if ($exercise['closed']) {
                $toClose[] = $exercise['code'];
            }
            if ($exercise['start'] <= $file->dossierDate && $file->dossierDate <= $exercise['end']) {
                $current = $exercise['start'];
            }
        }
        // The plan of the exercise the dossier starts in (PCG 2026 for an exercise opened in 2026).
        $this->chartInstaller->install($dossier, $this->charts->forExerciseStartingOn($current ?? $file->dossierDate), $actor);
        $this->entityManager->flush();
        $this->context->within($dossier, fn () => $this->installChart($dossier, $chartFile));
        $this->entityManager->flush();
        $this->context->within($dossier, fn () => $this->installThirdParties($dossier, $thirdPartyFile));
        // The analytic structure before any entry: each line takes its account's ventilation by default (lot 5).
        $this->context->within($dossier, fn () => $this->installAnalytics($dossier, $analyticsFile, $actor));
        $this->entityManager->flush();
        // The payroll before the entries: its payslips write their entries into the brouillard, validated with
        // the quarter's by date (review 4.7a), so that each journal's numbering stays chronological.
        $this->context->within($dossier, fn () => $this->installPayroll($dossier, $payrollFile, $actor));
        $this->context->within($dossier, fn () => $this->installEmployees($dossier, $employeeFile, $actor));
        $this->context->within($dossier, fn () => $this->installHiring($dossier, $hiringFile, $actor));
        $payrollEntries = [];
        $this->context->within($dossier, function () use ($dossier, $payslipFile, $payrollFile, $actor, &$payrollEntries): void {
            $payrollEntries = $this->payroll->install($dossier, $payslipFile, $payrollFile->bank, $actor);
        });
        $this->installEntries($dossierId, $previousExerciseFile, $actor);
        $this->closeExercises($dossierId, $toClose);
        $this->installEntries($dossierId, $entryFile, $actor, $payrollEntries);
        $dossier = $this->fresh($dossierId);
        $this->context->within($dossier, fn () => $this->installTemplates($dossier, $templateFile, $actor));
        $this->context->within($dossier, fn () => $this->installFixedAssets($dossier, $fixedAssetFile, $actor));
        $this->context->within($dossier, fn () => $this->installSubscriptions($dossier, $subscriptionFile, $actor, $at));
        $this->context->within($dossier, fn () => $this->installLetterings($dossier, $letteringFile, $actor));
        $this->context->within($dossier, fn () => $this->installSales($dossier, $salesFile, $actor));
        if ($year) {
            $this->context->within($dossier, fn () => $this->carryNumbering($dossier, $salesFile, DemoEntryFile::fromArray(...$this->part('year_2026'))));
        }
        $this->context->within($dossier, fn () => $this->installStock($dossier, $stockFile, $actor));
        if (!$year) {
            $this->context->within($dossier, fn () => $this->installBank($dossier, $bankFile, $actor));
        }
        $this->context->within($dossier, fn () => $this->installAnalyticMovements($dossier, $analyticsFile, $actor));
        $this->context->within($dossier, fn () => $this->installBudgets($dossier, $budgetFile, $actor));
        $this->context->within($dossier, function () use ($dossier, $financialFile, $actor): void {
            $errors = $this->financialAnalyses->saveRetreatments($dossier, $financialFile->retreatments, $actor);
            if ([] !== $errors) {
                throw new \InvalidArgumentException('financial_analysis.yaml : '.implode(' ', array_map(static fn (string $field, string $error): string => $field.' : '.$error, array_keys($errors), $errors)));
            }
        });
        $this->context->within($dossier, fn () => $this->installInvestments($dossier, $investmentFile, $actor));
        $this->context->within($dossier, fn () => $this->installInventory($dossier, $inventoryFile, $actor));
        $this->context->within($dossier, fn () => $this->installCorporateTax($dossier, $corporateTaxFile, $actor));
        $this->context->within($dossier, fn () => $this->installDocuments($dossier, $documentFile, $actor));
        if ($year) {
            // The year's template settles the day-to-day of 31/03 in April itself and carries neither the
            // mission of lot 2 nor the saved queries of lot 5 (year.yaml).
            $dossier = $this->extendToYearEnd((int) $dossier->getId(), $letteringFile, $actor, $at);
        } else {
            $this->context->within($dossier, fn () => $this->installDayToDay($dossier, $dayToDayFile, $actor));
            if (null !== $missionFile) {
                $this->context->within($dossier, fn () => $this->installMissionPieces($dossier, $missionFile, $actor));
            }
            $this->context->within($dossier, fn () => $this->installSqlQueries($dossier, $sqlQueryFile, $actor));
        }
        $this->auditTrail->inDossier(
            $dossier,
            AuditAction::DossierCreated,
            $actor,
            self::firstLine($dossier->getCompany()),
            ['dossier' => $dossier->getId(), 'kind' => DossierKind::Template->value, 'delivered' => $this->deliveryKey($year)],
        );
        $this->entityManager->flush();

        return $dossier;
    }

    /**
     * The first quarter's dossier carried to the end of its exercise (review 3.9, year.yaml): the date moved,
     * the payroll of April to December (payslips_2026.yaml), the subscriptions generated to the date, the
     * allocation of 2025's result through its entry template, the van's way out from its fiche, then the
     * entries of April to December (year_2026.yaml) drafted and validated by date with every draft of the
     * dossier (the drafts of 31/03 included) - each journal numbered in the order of its days -, the letterings
     * again, both banks' statements reconciled (bank_2026.yaml), the returns of VAT of January to November
     * filed and paid on the portal, the pièces of the platform and its history of September to December
     * (einvoicing.yaml, DemoEInvoicing), the sales numbering where the year left it, and its card.
     */
    private function extendToYearEnd(int $dossierId, DemoLetteringFile $letterings, string $actor, \DateTimeImmutable $at): Dossier
    {
        $file = DemoYearFile::fromArray(...$this->part('year'));
        $entryFile = DemoEntryFile::fromArray(...$this->part('year_2026'));
        $payslipFile = DemoPayslipFile::fromArray(...$this->part('payslips_2026'));
        $payrollBank = DemoPayrollFile::fromArray(...$this->part('payroll'))->bank;
        $bankFile = DemoBankFile::fromArray(...$this->part('bank_2026'));
        $dossier = $this->fresh($dossierId);
        $dossier->moveDate($file->dossierDate, $at);
        $dossier->describeInLibrary($file->library['title'], $file->library['description'], $file->library['level'], $file->library['processes']);
        $this->entityManager->flush();
        $this->context->within($dossier, function () use ($dossier, $payslipFile, $payrollBank, $file, $actor, $at): void {
            if (null !== $file->hires) {
                $this->installEmployees($dossier, $file->hires, $actor);
            }
            if (null !== $file->hiring) {
                $this->installHiring($dossier, $file->hiring, $actor);
            }
            $this->installLaterTerms($dossier, $file, $actor);
            $this->installExits($dossier, $file, $actor);
            if (null !== $file->fixedAssets) {
                $this->installFixedAssets($dossier, $file->fixedAssets, $actor);
            }
            $this->installDisposals($dossier, $file, $actor);
            if (null !== $file->stock) {
                $this->installStock($dossier, $file->stock, $actor);
            }
            $this->payroll->install($dossier, $payslipFile, $payrollBank, $actor);
            $outcome = $this->subscriptionRun->generate($dossier, $dossier->getDossierDate(), $actor, $at);
            if ([] !== $outcome->faults) {
                throw new \InvalidArgumentException('subscriptions.yaml : '.implode(' ', $outcome->faults));
            }
            $this->installAllocation($dossier, $file, $actor);
            foreach ($this->fixedAssets->findByDossier($dossier) as $asset) {
                if (null !== $asset->getDisposedOn() && !$this->fixedAssetDisposals->isPosted($dossier, $asset)) {
                    $check = $this->fixedAssetPostings->postDisposal($dossier, $asset, $actor);
                    if (!$check->posted) {
                        throw new \InvalidArgumentException('fixed_assets.yaml : '.$asset->getCode().', sortie : '.implode(' ', $check->errors));
                    }
                }
            }
            $this->entityManager->flush();
        });
        $drafts = [];
        $this->context->within($this->fresh($dossierId), function () use (&$drafts): void {
            $drafts = array_map(static fn (Entry $entry): int => (int) $entry->getId(), $this->entries->findDrafts());
        });
        $this->installEntries($dossierId, $entryFile, $actor, $drafts);
        $dossier = $this->fresh($dossierId);
        $this->context->within($dossier, fn () => $this->linkInvoices($dossier));
        $this->context->within($dossier, fn () => $this->installLetterings($dossier, $letterings, $actor, true));
        $this->context->within($dossier, fn () => $this->installBank($dossier, $bankFile, $actor, false));
        $this->context->within($dossier, fn () => $this->fileVatReturns($dossier, $actor, $at));
        if ($this->isEmpty('einvoicing')) {
            return $this->fresh($dossierId);
        }
        // The platform last (step 6.3k): its pièces are posted to entries that exist now, its invoices adopted from them.
        $this->context->within($dossier, fn () => $this->installDocuments($dossier, DemoDocumentFile::fromArray(...$this->part('einvoicing')), $actor));
        $this->context->within($dossier, fn () => $this->installOpenPieces($dossier, DemoDocumentFile::fromArray(...$this->part('einvoicing'), key: 'open_pieces'), $actor));
        $this->context->within($dossier, fn () => $this->eInvoicing->install($dossier, DemoEInvoicingFile::fromArray(...$this->part('einvoicing')), $entryFile, $actor, $at));
        $dossier = $this->fresh($dossierId);

        return $dossier;
    }

    /**
     * The year's template numbers its invoices on from the last one its entries carry (year_2026.yaml), once sales.yaml's
     * own documents have taken their numbers.
     */
    private function carryNumbering(Dossier $dossier, DemoSalesFile $file, DemoEntryFile $entries): void
    {
        $sequences = $this->entityManager->getRepository(SalesSequence::class);
        foreach (self::lastNumbers($entries, $file->numbering) as $last) {
            $sequences->findOneBy(['dossier' => $dossier, 'type' => $last['type'], 'year' => $last['year']])?->carryTo($last['last'], $last['date']);
        }
        $this->entityManager->flush();
    }

    /** The invoices sales.yaml left to post, each linked to the entry the year's file writes under its number. */
    private function linkInvoices(Dossier $dossier): void
    {
        foreach ($this->entityManager->getRepository(SalesDocument::class)->findBy(['dossier' => $dossier, 'type' => SalesDocumentType::Invoice, 'entry' => null]) as $invoice) {
            $entry = null === $invoice->getNumber() ? null : ($this->entries->findByDocumentReference($dossier, $invoice->getNumber())[0] ?? null);
            if (null !== $entry) {
                $invoice->linkEntry($entry);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * The sales numbering carried past the documents a file of entries numbers (« FV-2026-0186 »).
     *
     * @param list<Numbering> $numbering
     *
     * @return list<Numbering>
     */
    private static function lastNumbers(DemoEntryFile $file, array $numbering): array
    {
        foreach ($numbering as $index => $sequence) {
            $prefix = substr(SalesSequence::label($sequence['type'], $sequence['year'], 0), 0, -4);
            foreach ($file->entries as $entry) {
                $number = substr($entry['draft']->document, \strlen($prefix));
                if (str_starts_with($entry['draft']->document, $prefix) && ctype_digit($number) && (int) $number > $numbering[$index]['last']) {
                    $numbering[$index]['last'] = (int) $number;
                    $numbering[$index]['date'] = $entry['draft']->date ?? $numbering[$index]['date'];
                }
            }
        }

        return $numbering;
    }

    /** The general meeting's allocation, called through its entry template as F6 calls it, its typed lines filled. */
    private function installAllocation(Dossier $dossier, DemoYearFile $file, string $actor): void
    {
        $allocation = $file->allocation;
        $template = $this->entryTemplates->findOneByCode($dossier, $allocation['template']) ?? throw new \InvalidArgumentException('year.yaml : le modèle '.$allocation['template'].' n’existe pas.');
        $called = TemplateCall::lines($template, $allocation['date'], $allocation['result'], '', $allocation['thirdParty'], fn (string $number): ?Account => $this->accounts->findOneByNumber($dossier, $number));
        if ([] !== $called['errors']) {
            throw new \InvalidArgumentException('year.yaml : allocation : '.implode(' ', $called['errors']));
        }
        $lines = [];
        foreach ($called['lines'] as $line) {
            $typed = $allocation['lines'][$line->account] ?? null;
            if (0 === $line->debit + $line->credit && null === $typed) {
                continue;
            }
            $debit = 0 !== $line->debit ? Money::cents($line->debit) : null;
            $credit = null !== $typed ? $typed : (0 !== $line->credit ? Money::cents($line->credit) : null);
            $thirdParty = '' !== $line->thirdParty ? $line->thirdParty : (str_starts_with($line->account, '457') ? $allocation['thirdParty'] : '');
            $lines[] = new EntryLineDraft($line->account, $thirdParty, $line->label, $debit, $credit);
        }
        try {
            $this->ledger->draft($dossier, new EntryDraft($template->getJournal()->getCode(), $allocation['date'], $allocation['document'], $template->getLabel().' 2025 (assemblée du '.$allocation['date']->format('d/m/Y').')', $lines), $actor);
        } catch (EntryRefused $refusal) {
            throw new \InvalidArgumentException('year.yaml : allocation : '.implode(' ', $refusal->errors), 0, $refusal);
        }
        $this->entityManager->flush();
    }

    /**
     * Each month of the exercise whose deadline the date has passed: its return prepared as the books give it
     * (the « Préparée » of the CA3 screen at « Avertissements »), filed on the simulated portal on the day its
     * payment left the bank (the 15th of the next month for a credit), then paid - the payment already in the
     * books (TVA-AAAA-MM) is the one the portal reads. The date is put back afterwards.
     */
    private function fileVatReturns(Dossier $dossier, string $actor, \DateTimeImmutable $at): void
    {
        $date = $dossier->getDossierDate();
        foreach ($this->vatReturns->periods($dossier) as $row) {
            $period = $row['period'];
            $due = $this->vatFilings->dueOn($dossier, $period);
            if ($due > $date) {
                continue;
            }
            $paid = null;
            foreach ($this->entries->findByDocumentReference($dossier, VatSettlements::document($period)) as $entry) {
                if (JournalType::Bank === $entry->getJournal()->getType()) {
                    $paid = $entry->getEntryDate();
                }
            }
            $dossier->moveDate($paid ?? $period->end->modify('+15 days'), $at);
            $bench = $this->vatReturns->workbench($dossier, $period);
            $faults = $this->vatReturns->record($dossier, $bench, $bench->computation->values, true, false, $actor);
            if ([] !== $faults) {
                throw new \InvalidArgumentException('TVA '.$period->label().' : '.implode(' ', $faults));
            }
            $bench = $this->vatReturns->workbench($dossier, $period);
            $filing = $this->vatFilings->file($dossier, $bench, $actor);
            if (\is_array($filing)) {
                throw new \InvalidArgumentException('TVA '.$period->label().' : '.implode(' ', array_map(static fn (PortalFault $fault): string => $fault->motive, $filing)));
            }
            if ($filing->getAmountDue() > 0) {
                $this->vatFilings->pay($dossier, $filing, $bench, $actor);
            }
            $this->entityManager->flush();
        }
        $dossier->moveDate($date, $at);
        $this->entityManager->flush();
    }

    /**
     * Its payroll settings (step 4.1): the establishment and the bodies, then the standard plan de
     * paie - paid to those bodies - and its own rubriques, each checked by the fiche's rules.
     */
    private function installPayroll(Dossier $dossier, DemoPayrollFile $file, string $actor): void
    {
        $idccs = array_map(static fn (CollectiveAgreement $agreement): string => $agreement->getIdcc(), $this->agreements->findAllByIdcc());
        $fields = PayrollEstablishmentRules::check($file->establishment, $idccs) ?? throw new \InvalidArgumentException('payroll.yaml : establishment : '.implode(' ', $file->establishment->errors));
        $establishment = new PayrollEstablishment($dossier, $fields->headcount, $fields->workAccidentRate, $fields->mobilityRate, $fields->monthlyHours);
        // Before the plan: its conventional rubriques come with an agreement that carries their clause (step 9A.6).
        $establishment->applyAgreement(null === $fields->agreementIdcc ? null : $this->agreements->findOneByIdcc($fields->agreementIdcc));
        $this->entityManager->persist($establishment);
        foreach ($file->bodies as $body) {
            $this->entityManager->persist(new PayrollBody($dossier, $body['kind'], $body['name'], $body['reference'], $body['account']));
        }
        $this->entityManager->flush();
        $this->payrollPlan->installStandard($dossier, $actor, $file->items);
        $this->entityManager->flush();
        $this->payrollPlan->install($dossier, $file->items, [], 'payroll.yaml');
        $this->entityManager->flush();
    }

    /**
     * Its employees (step 4.2a), through the fiche's own door: each hired with its first terms, then
     * each later terms from its day. A fault names the matricule and installs nothing more.
     */
    private function installEmployees(Dossier $dossier, DemoEmployeeFile $file, string $actor): void
    {
        foreach ($file->employees as $drafts) {
            $employee = null;
            foreach ($drafts as $draft) {
                $fields = $this->employees->check($draft, $dossier, $employee)
                    ?? throw new \InvalidArgumentException(\sprintf('employees.yaml : %s (%s) : %s', $draft->registrationNumber, $draft->termsFrom, implode(' ', $draft->errors)));
                if (null === $employee) {
                    $employee = $this->employees->create($dossier, $fields, $actor);
                } else {
                    $this->employees->update($employee, $fields, $actor);
                }
                $this->entityManager->flush();
            }
        }
    }

    /**
     * The terms this template alone carries (year.yaml, step 9A.13), through the fiche's own door: the row in force on the
     * day, its salary and level changed, saved from that day.
     */
    private function installLaterTerms(Dossier $dossier, DemoYearFile $file, string $actor): void
    {
        foreach ($file->terms as $row) {
            $employee = $this->employeeRepository->findOneByNumber($dossier, $row['number']) ?? throw new \InvalidArgumentException('year.yaml : terms : le salarié '.$row['number'].' n’existe pas.');
            $draft = EmployeeDraft::of($employee, $employee->termsAt($row['from']));
            $draft->termsFrom = $row['from']->format('Y-m-d');
            $draft->baseSalary = $row['salary']->cents;
            $draft->agreementLevel = $row['level'] ?? $draft->agreementLevel;
            $draft->classification = $row['classification'] ?? $draft->classification;
            $fields = $this->employees->check($draft, $dossier, $employee)
                ?? throw new \InvalidArgumentException(\sprintf('year.yaml : terms : %s (%s) : %s', $row['number'], $draft->termsFrom, implode(' ', $draft->errors)));
            $this->employees->update($employee, $fields, $actor);
            $this->entityManager->flush();
        }
    }

    /** The year's departures (step 9B.6), recorded as « Fin de contrat » records them, before the months that read them. */
    private function installExits(Dossier $dossier, DemoYearFile $file, string $actor): void
    {
        foreach ($file->exits as $exit) {
            $employee = $this->employeeRepository->findOneByNumber($dossier, $exit['number']) ?? throw new \InvalidArgumentException('year.yaml : exits : le salarié '.$exit['number'].' n’existe pas.');
            $fields = $this->employeeExits->check($exit['draft'], $employee)
                ?? throw new \InvalidArgumentException(\sprintf('year.yaml : exits : %s : %s', $exit['number'], implode(' ', $exit['draft']->errors)));
            $this->employeeExits->record($employee, $fields, $actor);
            $this->entityManager->flush();
        }
    }

    /** The year's ways out of assets already on the register; their entries are posted with the register's below. */
    private function installDisposals(Dossier $dossier, DemoYearFile $file, string $actor): void
    {
        foreach ($file->disposals as $code => $disposal) {
            $asset = null;
            foreach ($this->fixedAssets->findByDossier($dossier) as $candidate) {
                $asset = $candidate->getCode() === (string) $code ? $candidate : $asset;
            }
            $asset ??= throw new \InvalidArgumentException('year.yaml : disposals : l’immobilisation '.$code.' n’existe pas.');
            $out = $this->fixedAssetDisposals->check($disposal, $dossier, $asset)
                ?? throw new \InvalidArgumentException(\sprintf('year.yaml : disposals : %s : %s', $code, implode(' ', $disposal->errors)));
            $this->fixedAssetDisposals->record($dossier, $asset, $out, $actor);
            $this->entityManager->flush();
        }
    }

    /** Its DPAE (step 4.2b), deposited on the simulated social portal on their day: a rejection installs nothing more. */
    private function installHiring(Dossier $dossier, DemoHiringFile $file, string $actor): void
    {
        foreach ($file->declarations as $declaration) {
            $employee = $this->employeeRepository->findOneByNumber($dossier, $declaration['number']) ?? throw new \InvalidArgumentException('hiring.yaml : le salarié '.$declaration['number'].' n’existe pas.');
            $outcome = $this->hiring->declare($employee, $declaration['on'], $actor);
            if (\is_array($outcome)) {
                throw new \InvalidArgumentException(\sprintf('hiring.yaml : %s : %s', $declaration['number'], implode(' ', array_map(static fn (PortalFault $fault): string => $fault->motive, $outcome))));
            }
            $this->entityManager->flush();
        }
    }

    /**
     * Its sales (step 2.3): the articles through their fiche's door, the numbering the books already
     * used, then the commercial documents through SalesDocuments - drafted, transformed, validated
     * in the file's order. A fault names its place and installs nothing more.
     */
    private function installSales(Dossier $dossier, DemoSalesFile $file, string $actor): void
    {
        foreach ($file->articles as $draft) {
            $fields = $this->articleSheet->check($draft, $dossier) ?? throw new \InvalidArgumentException(\sprintf('sales.yaml : article %s : %s', $draft->code, implode(' ', $draft->errors)));
            $this->articleSheet->create($dossier, $fields, $actor);
            $this->entityManager->flush();
        }
        foreach ($file->numbering as $sequence) {
            $this->entityManager->persist(new SalesSequence($dossier, $sequence['type'], $sequence['year'], $sequence['last'], $sequence['date']));
        }
        $this->entityManager->flush();
        $made = [];
        foreach ($file->documents as $index => $entry) {
            if (null !== $entry['draft']) {
                $fields = $this->salesDocuments->check($entry['draft'], $dossier, $entry['type']) ?? throw new \InvalidArgumentException(\sprintf('sales.yaml : documents[%d] : %s', $index, implode(' ', $entry['draft']->errors)));
                $document = $this->salesDocuments->create($dossier, $entry['type'], $fields, $actor);
            } else {
                $document = $this->salesDocuments->transform($made[$entry['madeFrom'] ?? 0], $entry['type'], $actor);
                if (isset($entry['date'])) {
                    $draft = SalesDocumentDraft::of($document);
                    $draft->date = $entry['date']->format('Y-m-d');
                    $this->salesDocuments->update($document, $this->salesDocuments->check($draft, $dossier, $entry['type']) ?? throw new \InvalidArgumentException(\sprintf('sales.yaml : documents[%d] : %s', $index, implode(' ', $draft->errors))), $actor);
                }
            }
            $this->entityManager->flush();
            if ($entry['validate']) {
                $refusals = $this->salesDocuments->validationRefusals($document);
                if ([] !== $refusals) {
                    throw new \InvalidArgumentException(\sprintf('sales.yaml : documents[%d] : %s', $index, implode(' ', $refusals)));
                }
                $this->salesDocuments->validate($document, $actor);
            }
            $made[$index] = $document;
        }
    }

    /** Its letterings, each an automatic lettering of one account: one that finds nothing installs nothing more. */
    /**
     * Its bank (step 2.6a): the assignment rules, then each statement imported through its CSV - the
     * account's movements of its days as the books carry them, but those the bank has not passed,
     * plus the bank's own lines -, the reconciled ones pointed entry by entry and validated.
     */
    private function installBank(Dossier $dossier, DemoBankFile $file, string $actor, bool $byLine = true): void
    {
        foreach ($file->rules as $rule) {
            $this->bankRules->save($dossier, null, $rule['pattern'], $rule['account'], $rule['vatRate'], $rule['label'], $actor);
        }
        $closing = [];
        foreach ($file->statements as $index => $definition) {
            $journal = $this->journalRepository->findOneByCode($dossier, $definition['journal']) ?? throw new \InvalidArgumentException(\sprintf('bank.yaml : statements[%d] : journal %s inconnu.', $index, $definition['journal']));
            $account = $journal->getCounterpartAccount() ?? throw new \InvalidArgumentException(\sprintf('bank.yaml : statements[%d] : %s n’est pas un journal de banque.', $index, $definition['journal']));
            // Each line with the entry it comes from (none for the bank's own), in date order - the
            // bank's lines take their place among the books', which keep theirs.
            $rows = [];
            foreach ($this->ledgerReader->movements($account, $definition['from'], $definition['to'], EntryScope::WithDrafts) as $movement) {
                $entry = $movement->line->getEntry();
                if (JournalType::Opening === $entry->getJournal()->getType() || \in_array($entry->getDocument(), $definition['omit'], true)) {
                    continue;
                }
                $rows[] = [['date' => $entry->getEntryDate(), 'label' => mb_strtoupper($entry->getLabel()), 'amount' => $movement->line->getDebit()->minus($movement->line->getCredit())], $entry];
            }
            foreach ($definition['extra'] as $line) {
                $rows[] = [$line, null];
            }
            usort($rows, static fn (array $one, array $other): int => $one[0]['date'] <=> $other[0]['date']);
            $opening = $closing[$definition['journal']] ?? $this->bankStatements->booksBefore($journal, $definition['from']);
            $csv = StatementCsv::write(array_map(static fn (array $row): array => $row[0], $rows));
            $statement = $this->bankStatements->import($journal, $definition['number'], $definition['from'], $definition['to'], $opening, $csv, \sprintf('releve-%s-%02d.csv', mb_strtolower($definition['journal']), $definition['number']), $actor);
            $closing[$definition['journal']] = $statement->getClosingBalance();
            if ($definition['reconciled']) {
                $lineIds = [];
                $entryIds = [];
                foreach ($statement->getLines() as $position => $line) {
                    $entry = $rows[$position][1];
                    if (null === $entry) {
                        continue;
                    }
                    if ($byLine) {
                        $this->pointings->point($statement, [(int) $line->getId()], [(int) $entry->getId()], $actor);
                    }
                    $lineIds[] = (int) $line->getId();
                    $entryIds[] = (int) $entry->getId();
                }
                // The year's statements (bank_2026.yaml) are pointed whole, under one letter: a pointing reads every
                // movement of the account, and twelve months line by line took minutes.
                if (!$byLine && [] !== $lineIds) {
                    $this->pointings->point($statement, $lineIds, $entryIds, $actor);
                }
                $this->pointings->validate($statement, $actor);
            }
        }
        $this->entityManager->flush();
    }

    /** Its stock (step 2.5): each movement checked and recorded by StockMovements, the screen's door. */
    private function installStock(Dossier $dossier, DemoStockFile $file, string $actor): void
    {
        foreach ($file->movements as $index => $draft) {
            $fields = $this->stockMovements->check($draft, $dossier) ?? throw new \InvalidArgumentException(\sprintf('stock.yaml : movements[%d] : %s', $index, implode(' ', $draft->errors)));
            $this->stockMovements->record($dossier, $fields, $actor);
        }
    }

    /** Axes, sections, keys and accounts' settings through AnalyticStructure, at the dossier's level: a refusal fails the installation. */
    private function installAnalytics(Dossier $dossier, DemoAnalyticsFile $file, string $actor): void
    {
        $fail = static fn (string $where, array $errors) => [] === $errors ? null : throw new \InvalidArgumentException('analytics.yaml : '.$where.' : '.implode(' ', $errors));
        foreach ($file->axes as $axis) {
            $fail($axis['code'], $this->analyticStructure->createAxis($dossier, $axis['code'], $axis['label'], $actor));
            $created = $this->analyticAxes->findOneBy(['dossier' => $dossier, 'code' => $axis['code']]) ?? throw new \LogicException('The axis was created.');
            foreach ($axis['sections'] as $section) {
                $fail($section['code'], $this->analyticStructure->createSection($created, $section['code'], $section['label'], $actor));
            }
        }
        foreach ($file->keys as $key) {
            $fail($key['code'], $this->analyticStructure->saveKey($dossier, null, $key['code'], $key['label'], $key['spec'], $this->assistanceLevels->for($dossier), $actor)['errors']);
        }
        foreach ($file->accounts as $setting) {
            $account = $this->accounts->findOneByNumber($dossier, $setting['account']) ?? throw new \InvalidArgumentException('analytics.yaml : le compte '.$setting['account'].' n’est pas dans le plan.');
            $fail($setting['account'], $this->analyticStructure->saveAccountSetting($account, $setting['spec'], $setting['nonIncorporable'], $this->assistanceLevels->for($dossier), $actor)['errors']);
        }
    }

    /** The analytic operations, once the entries are in (AnalyticMovements), then the cost studies and their partial hypotheses (CostStudies, steps 5.2a and 5.2b). */
    private function installAnalyticMovements(Dossier $dossier, DemoAnalyticsFile $file, string $actor): void
    {
        foreach ($file->movements as $index => $movement) {
            $errors = $this->analyticMovements->record($dossier, $movement['kind'], $movement['date'], $movement['label'], $movement['account'], $movement['lines'], $actor);
            if ([] !== $errors) {
                throw new \InvalidArgumentException('analytics.yaml : movements['.$index.'] : '.implode(' ', $errors));
            }
        }
        foreach ($file->costStudies as $index => $study) {
            $this->demoCostStudies->write($dossier, $study, $actor, 'analytics.yaml : cost_studies['.$index.']');
        }
    }

    /** The budgets (Budgets, step 5.3): each created, then its forecast, products and materials saved, then its steps 4 to 7. */
    private function installInvestments(Dossier $dossier, DemoInvestmentFile $file, string $actor): void
    {
        foreach ($file->studies as $index => $study) {
            $fail = static fn (array $errors) => [] === $errors ? null : throw new \InvalidArgumentException('investments.yaml : studies['.$index.'] : '.implode(' ', array_map(static fn (string $field, string $error): string => $field.' : '.$error, array_keys($errors), $errors)));
            $created = $this->investments->create($dossier, $study['label'], $actor);
            $fail($created['errors']);
            $entity = $created['study'] ?? throw new \LogicException('Created.');
            $fail($this->investments->saveProject($entity, ['label' => $study['label'], 'comment' => ''] + $study['project'], $study['revenues'], $study['charges'], $actor));
            $fail($this->investments->saveFinancing($entity, $study['financing'], '', $actor));
        }
    }

    /**
     * The hypotheses of the inventory work (step 3.5), through its door: the amounts and percentages of the
     * file, in euros, become the cents the form posts by the cycle's own columns.
     */
    private function installInventory(Dossier $dossier, DemoInventoryFile $file, string $actor): void
    {
        $exercise = null;
        foreach ($this->inventoryExercises->findByDossier($dossier) as $candidate) {
            $exercise = $candidate->getCode() === $file->exercise ? $candidate : $exercise;
        }
        if (null === $exercise) {
            throw new \InvalidArgumentException(\sprintf('inventory.yaml : l’exercice %s n’existe pas.', $file->exercise));
        }
        foreach ($file->works as $kind => $lines) {
            $cycle = InventoryWorkKind::from((string) $kind);
            $fields = $this->inventory->assistant($cycle)->fields($this->inventory->context($dossier, $exercise, $cycle));
            $posted = [];
            foreach ($lines as $line) {
                foreach ($fields as $field) {
                    if (isset($line[$field->key]) && \in_array($field->type, [InventoryFieldType::Amount, InventoryFieldType::Hundredths], true)) {
                        $line[$field->key] = (string) Money::euros($line[$field->key])->cents;
                    }
                }
                $posted[] = $line;
            }
            $saved = $this->inventory->save($dossier, $exercise, $cycle, $posted, $actor);
            if ([] !== $saved['errors']) {
                throw new \InvalidArgumentException(\sprintf('inventory.yaml : works.%s : %s', (string) $kind, json_encode($saved['errors'], \JSON_UNESCAPED_UNICODE)));
            }
        }
    }

    /** What the corporate tax keeps (step 3.7a), through its door: the tax of reference, the deficits carried, the capital. */
    private function installCorporateTax(Dossier $dossier, DemoCorporateTaxFile $file, string $actor): void
    {
        $exercise = null;
        foreach ($this->inventoryExercises->findByDossier($dossier) as $candidate) {
            $exercise = $candidate->getCode() === $file->exercise ? $candidate : $exercise;
        }
        $bench = null === $exercise ? null : $this->corporateTax->workbench($dossier, $exercise, true);
        if (null === $bench) {
            throw new \InvalidArgumentException(\sprintf('corporate_tax.yaml : l’exercice %s n’existe pas ou n’a pas d’états financiers.', $file->exercise));
        }
        $errors = $this->corporateTax->save($dossier, $bench, [], [], [
            'reference_tax' => (string) $file->referenceTax,
            'carried_forward' => (string) $file->carriedForward,
            'sme_capital' => $file->smeCapital ? '1' : '0',
        ], $actor);
        if ([] !== $errors) {
            throw new \InvalidArgumentException('corporate_tax.yaml : '.json_encode($errors, \JSON_UNESCAPED_UNICODE));
        }
    }

    /** The saved queries (Requêteur SQL, step 5.6): each run on the dossier's base as it now stands, saved with its result. */
    private function installSqlQueries(Dossier $dossier, DemoSqlQueryFile $file, string $actor): void
    {
        $path = $this->sqlDatabases->write($dossier);
        try {
            foreach ($file->queries as $index => $query) {
                $saved = $this->sqlQueries->save($dossier, null, $query['title'], $query['sql'], SqlDatabaseFile::run($path, $query['sql'])->toArray(), '', $actor);
                if ([] !== $saved['errors']) {
                    throw new \InvalidArgumentException('sql_queries.yaml : queries['.$index.'] : '.implode(' ', $saved['errors']));
                }
            }
        } finally {
            @unlink($path);
        }
    }

    private function installBudgets(Dossier $dossier, DemoBudgetFile $file, string $actor): void
    {
        foreach ($file->budgets as $index => $budget) {
            $fail = static fn (array $errors) => [] === $errors ? null : throw new \InvalidArgumentException('budgets.yaml : budgets['.$index.'] : '.implode(' ', array_map(static fn (string $field, string $error): string => $field.' : '.$error, array_keys($errors), $errors)));
            $created = $this->budgets->create($dossier, $budget['label'], $budget['firstMonth'], $budget['months'], $actor);
            $fail($created['errors']);
            $entity = $created['budget'] ?? throw new \LogicException('Created.');
            $fail($this->budgets->saveForecast($entity, ['label' => $budget['label'], 'firstMonth' => $budget['firstMonth'], 'months' => $budget['months'], 'comment' => ''], $budget['forecast'], $actor));
            $fail($this->budgets->saveProducts($entity, $budget['products'], '', $actor));
            $fail($this->budgets->saveMaterials($entity, $budget['materials'], '', $actor));
            $steps = $budget['steps'];
            if (null !== $steps['cash']) {
                $fail($this->budgets->saveCash($entity, $steps['cash']['terms'], $steps['cash']['opening'], $steps['cash']['lines'], $steps['cash']['investments'], '', $actor));
            }
            if (null !== $steps['statements']) {
                $fail($this->budgets->saveStatements($entity, $steps['statements']['costs'], $steps['statements']['taxRate'], '', $actor));
            }
            if (null !== $steps['variances']) {
                $fail($this->budgets->saveVariances($entity, $steps['variances']['months'], $steps['variances']['actuals'], $steps['variances']['article'], $steps['variances']['production'], $steps['variances']['elements'], '', $actor));
            }
            if ([] !== $steps['tracking']) {
                $fail($this->budgets->saveTracking($entity, $steps['tracking'], '', $actor));
            }
        }
    }

    /** @param bool $again the year's template letters the file's accounts again: one with nothing left to letter is skipped */
    private function installLetterings(Dossier $dossier, DemoLetteringFile $file, string $actor, bool $again = false): void
    {
        foreach ($file->letterings as $index => $lettering) {
            $where = 'letterings.yaml : letterings['.$index.']';
            $account = $this->accounts->findOneByNumber($dossier, $lettering['account']) ?? throw new \InvalidArgumentException($where.' : le compte '.$lettering['account'].' n’est pas dans le plan.');
            $thirdParty = null === $lettering['thirdParty'] ? null : ($this->thirdParties->findOneByCode($dossier, $lettering['thirdParty']) ?? throw new \InvalidArgumentException($where.' : le tiers '.$lettering['thirdParty'].' n’existe pas.'));
            try {
                $this->lettering->letterProposals($dossier, LetteringKey::of($account, $thirdParty), $lettering['mode'], $actor);
            } catch (LetteringRefused $refused) {
                if ($again) {
                    continue;
                }
                throw new \InvalidArgumentException($where.' : '.$refused->getMessage(), previous: $refused);
            }
        }
    }

    /**
     * The pièces of January (review 2.12a): each printed by the generator of pièces as the teacher's
     * form would, arriving on its own date, posted to the entry entries.yaml wrote under its number.
     */
    private function installDocuments(Dossier $dossier, DemoDocumentFile $file, string $actor): void
    {
        foreach ($file->orders as $index => $order) {
            $where = 'documents.yaml : pieces['.$index.'] ('.$order->number.')';
            $invoice = $this->invoices->prepare($dossier, $order) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $order->errors));
            $entry = $this->entries->findByDocumentReference($dossier, $order->number)[0] ?? throw new \InvalidArgumentException($where.' : aucune écriture ne porte cette pièce.');
            foreach ($this->invoices->generate($dossier, $invoice, $actor) as $document) {
                $this->documents->scheduleArrival($document, $invoice->operation->date, $actor);
                $document->posted($entry);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * The pièces einvoicing.yaml leaves « à traiter » (step 6.3k2): printed by the generator, arriving on their own
     * date, posted to no entry - the invoices a copy of the year receives on the platform and its student answers.
     */
    private function installOpenPieces(Dossier $dossier, DemoDocumentFile $file, string $actor): void
    {
        foreach ($file->orders as $index => $order) {
            $where = 'einvoicing.yaml : open_pieces['.$index.'] ('.$order->number.')';
            $invoice = $this->invoices->prepare($dossier, $order) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $order->errors));
            foreach ($this->invoices->generate($dossier, $invoice, $actor) as $document) {
                $this->documents->scheduleArrival($document, $invoice->operation->date, $actor);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * The pièces of April the mission of lot 2 is played on (review 2.12b): printed by the
     * generator, arriving on their own date, left « à traiter », each with the errors the teacher
     * slips into it - a refused error fails the installation, named.
     */
    private function installMissionPieces(Dossier $dossier, DemoMissionFile $file, string $actor): void
    {
        foreach ($file->pieces as $index => $piece) {
            $where = 'mission.yaml : pieces['.$index.'] ('.$piece['order']->number.')';
            $invoice = $this->invoices->prepare($dossier, $piece['order']) ?? throw new \InvalidArgumentException($where.' : '.implode(' ', $piece['order']->errors));
            $made = $this->invoices->generate($dossier, $invoice, $actor);
            foreach ($made as $rank => $document) {
                // A doublon's second arrival comes the day after the first.
                $this->documents->scheduleArrival($document, $invoice->operation->date->modify('+'.$rank.' day'), $actor);
            }
            $this->entityManager->flush();
            foreach ($piece['errors'] as $error) {
                $refusal = $this->preparation->slip($made[0], $error['target'], $error['place'], $error['wrong'], $actor);
                if (null !== $refusal) {
                    throw new \InvalidArgumentException($where.' : '.$error['target'].' : '.$refusal);
                }
            }
        }
        $this->entityManager->flush();
    }

    /** The end of March's payments and an inventory counted in part (review 2.12a), through their doors. */
    private function installDayToDay(Dossier $dossier, DemoDayToDayFile $file, string $actor): void
    {
        foreach ($file->payments as $index => $payment) {
            $where = 'day_to_day.yaml : payments['.$index.'] ('.$payment['reference'].')';
            $party = $this->thirdParties->findOneByCode($dossier, $payment['thirdParty']) ?? throw new \InvalidArgumentException($where.' : le tiers '.$payment['thirdParty'].' n’existe pas.');
            $ids = [];
            foreach ($payment['invoices'] as $document) {
                foreach ($this->payments->openInvoices($party, $payment['direction']) as $open) {
                    if ($open->entry->getDocument() === $document) {
                        $ids[] = (int) $open->entry->getId();
                    }
                }
            }
            if (\count($ids) !== \count($payment['invoices'])) {
                throw new \InvalidArgumentException($where.' : une facture nommée n’est pas à régler.');
            }
            try {
                $this->payments->record($dossier, new PaymentRequest($payment['direction'], $payment['method'], $payment['thirdParty'], $payment['journal'], $payment['date'], $payment['reference'], $payment['amount'], null, $ids), $actor);
            } catch (BankingRefused $refused) {
                throw new \InvalidArgumentException($where.' : '.$refused->getMessage(), previous: $refused);
            }
        }
        foreach ($file->counts as $index => $count) {
            $opened = $this->stockCounts->open($dossier, $count['date'], $count['location'], $actor);
            $lines = [];
            foreach ($opened->getLines() as $line) {
                $lines[] = new StockCountLine($line->article, $count['counted'][$line->article] ?? null);
            }
            $this->stockCounts->save($opened, $lines, $actor);
        }
    }

    /** Its third parties, each checked as the form checks it: a fault names the code and installs nothing. */
    private function installThirdParties(Dossier $dossier, DemoThirdPartyFile $file): void
    {
        $codes = [];
        $auxiliaries = [];
        foreach ($file->drafts as $draft) {
            $fields = ThirdPartyRules::check(
                $draft,
                fn (string $number) => $this->accounts->findOneByNumber($dossier, $number),
                static fn (string $code): ?string => $codes[$code] ?? null,
                static fn (string $code): ?string => $auxiliaries[$code] ?? null,
            );
            if (null === $fields) {
                throw new \InvalidArgumentException(\sprintf('third_parties.yaml : %s : %s', $draft->code, implode(' ', $draft->errors)));
            }
            $codes[$draft->code] = $draft->name;
            if (null !== $fields->auxiliaryCode) {
                $auxiliaries[$fields->auxiliaryCode] = $draft->name;
            }
            $thirdParty = new ThirdParty($dossier, $draft->code, $fields->kind, $draft->name);
            ThirdPartySheet::write($thirdParty, $draft, $fields);
            $this->entityManager->persist($thirdParty);
        }
    }

    /**
     * Its entries, through the Ledger like any other: drafted one by one in the file's order (by
     * date), then those marked validated validated in that order, a batch at a time (numbered by
     * date, as a person validating each month would). One the Ledger refuses names the entry and
     * stops the install.
     */
    /**
     * Its entries, drafted then validated with those the payroll wrote (`$alsoValidate`), all by date - each
     * journal numbered in the order of its days.
     *
     * @param list<int> $alsoValidate
     */
    private function installEntries(int $dossierId, DemoEntryFile $file, string $actor, array $alsoValidate = []): void
    {
        $toValidate = $alsoValidate;
        foreach (array_chunk($file->entries, self::DRAFT_BATCH, true) as $batch) {
            $dossier = $this->fresh($dossierId);
            $this->context->within($dossier, function () use ($dossier, $batch, $actor, &$toValidate): void {
                foreach ($batch as $index => $entry) {
                    try {
                        $written = $this->ledger->draft($dossier, $entry['draft'], $actor, $entry['origin']);
                    } catch (EntryRefused $refusal) {
                        throw new \InvalidArgumentException(\sprintf('entries.yaml : entries[%d] (%s) : %s', $index, $entry['draft']->document, implode(' ', $refusal->errors)), 0, $refusal);
                    }
                    if ($entry['validated']) {
                        $toValidate[] = (int) $written->getId();
                    }
                }
            });
        }
        $dossier = $this->fresh($dossierId);
        $this->context->within($dossier, function () use (&$toValidate): void {
            $toValidate = array_map(static fn (Entry $entry): int => (int) $entry->getId(), $this->entries->findBy(['id' => $toValidate], ['entryDate' => 'ASC', 'id' => 'ASC']));
        });
        foreach (array_chunk($toValidate, self::VALIDATION_BATCH) as $batch) {
            $dossier = $this->fresh($dossierId);
            $this->context->within($dossier, function () use ($batch, $actor): void {
                try {
                    $this->ledger->validate($this->entries->findBy(['id' => $batch], ['entryDate' => 'ASC', 'id' => 'ASC']), $actor);
                } catch (EntryRefused $refusal) {
                    throw new \InvalidArgumentException('entries.yaml : '.implode(' ', $refusal->errors), 0, $refusal);
                }
            });
        }
    }

    /**
     * The exercises the company file says closed, closed with their months once their entries are
     * in - as the year-end closing will (lot 3): the demonstration installs a past year it never ran.
     *
     * @param list<string> $codes
     */
    private function closeExercises(int $dossierId, array $codes): void
    {
        $dossier = $this->fresh($dossierId);
        $this->context->within($dossier, function () use ($dossier, $codes): void {
            foreach ($this->inventoryExercises->findByDossier($dossier) as $exercise) {
                if (\in_array($exercise->getCode(), $codes, true)) {
                    $exercise->close();
                    foreach ($this->periods->findByExercise($exercise) as $period) {
                        $period->close();
                    }
                }
            }
            $this->entityManager->flush();
        });
    }

    /** The dossier read again in an entity manager cleared of what the previous batch loaded. */
    private function fresh(int $dossierId): Dossier
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Dossier::class, $dossierId) ?? throw new \LogicException('The demonstration is being written.');
    }

    /** Its entry templates, each checked as the fiche checks it: a fault names the code and installs nothing. */
    private function installTemplates(Dossier $dossier, TemplateFile $file, string $actor): void
    {
        foreach ($file->drafts as $draft) {
            $fields = $this->templateSheet->check($draft, $dossier);
            if (null === $fields) {
                throw new \InvalidArgumentException(\sprintf('templates.yaml : %s : %s', $draft->code, implode(' ', $draft->errors)));
            }
            $this->templateSheet->create($dossier, $fields, $actor);
            // Flushed one by one: the next one's code is checked against the database.
            $this->entityManager->flush();
        }
        // Then those every dossier receives (constitution, capital, allocation of the result).
        $this->standardTemplates->install($dossier, $actor);
    }

    /** Its fixed assets (step 3.4), each checked as the fiche checks it: a fault names the code and installs nothing. */
    private function installFixedAssets(Dossier $dossier, DemoFixedAssetFile $file, string $actor): void
    {
        foreach ($file->drafts as $draft) {
            $values = $this->fixedAssetSheet->check($draft, $dossier);
            if (null === $values) {
                throw new \InvalidArgumentException(\sprintf('fixed_assets.yaml : %s : %s', $draft->code, implode(' ', $draft->errors)));
            }
            $asset = $this->fixedAssetSheet->create($dossier, $values, $actor);
            // Flushed one by one: the next one's code is checked against the database.
            $this->entityManager->flush();
            $disposal = $file->disposals[$values->code] ?? null;
            if (null !== $disposal) {
                $out = $this->fixedAssetDisposals->check($disposal, $dossier, $asset);
                if (null === $out) {
                    throw new \InvalidArgumentException(\sprintf('fixed_assets.yaml : %s, sortie : %s', $values->code, implode(' ', $disposal->errors)));
                }
                $this->fixedAssetDisposals->record($dossier, $asset, $out, $actor);
                $this->entityManager->flush();
            }
        }
    }

    /**
     * Its subscriptions, each checked as the fiche checks it (a fault names the subscription and
     * installs nothing), then generated up to the dossier's date like « Générer jusqu'au ».
     */
    private function installSubscriptions(Dossier $dossier, DemoSubscriptionFile $file, string $actor, \DateTimeImmutable $at): void
    {
        foreach ($file->drafts as $draft) {
            $fields = $this->subscriptionSheet->check($draft, $dossier);
            if (null === $fields) {
                throw new \InvalidArgumentException(\sprintf('subscriptions.yaml : %s : %s', $draft->label, implode(' ', $draft->errors)));
            }
            $this->subscriptionSheet->create($dossier, $fields, $actor);
        }
        $this->entityManager->flush();
        $outcome = $this->subscriptionRun->generate($dossier, $dossier->getDossierDate(), $actor, $at);
        if ([] !== $outcome->faults) {
            throw new \InvalidArgumentException('subscriptions.yaml : '.implode(' ', $outcome->faults));
        }
    }

    /** The demonstration's own accounts over the reference copy, then its journals. */
    private function installChart(Dossier $dossier, DemoChartFile $file): void
    {
        $byNumber = [];
        foreach ($file->accounts as $entry) {
            $account = $this->accounts->findOneByNumber($dossier, $entry['number']);
            if (null === $account) {
                $account = new Account($dossier, $entry['number'], $entry['label'], AccountNumber::isLettrableByDefault($entry['number']), AccountNumber::isCollectiveByDefault($entry['number']), AccountOrigin::Created);
                $this->entityManager->persist($account);
            } else {
                $account->describe($entry['number'], $entry['label'], $account->isLettrable(), $account->isCollective());
            }
            $byNumber[$entry['number']] = $account;
        }
        foreach ($file->journals as $entry) {
            $counterpart = null;
            if (null !== $entry['counterpart']) {
                $counterpart = $byNumber[$entry['counterpart']] ?? $this->accounts->findOneByNumber($dossier, $entry['counterpart'])
                    ?? throw new \InvalidArgumentException(\sprintf('journals.yaml : %s : le compte %s n’est pas dans le plan.', $entry['code'], $entry['counterpart']));
            }
            $this->entityManager->persist(new Journal($dossier, $entry['code'], $entry['label'], $entry['type'], $counterpart));
        }
    }
}
