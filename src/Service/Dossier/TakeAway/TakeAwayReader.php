<?php

declare(strict_types=1);

namespace App\Service\Dossier\TakeAway;

use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Mission\MissionModule;
use App\Enum\Payroll\SocialFilingNature;
use App\Enum\Sales\SalesDocumentType;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\SocialFilingRepository;
use App\Repository\Sales\SalesDocumentRepository;
use App\Repository\SqlLab\SqlQueryRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\MissionModuleAccess;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Pdf\PdfDeferral;
use App\Service\Shared\Storage\DossierFiles;
use App\Service\SqlLab\SqlProjection;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Reads a dossier for its archive (step 6.4a): every state, bulletin, invoice and the FEC are asked of **their own
 * screen**, as a sub-request in the name of the person who asked - what that screen would answer them now, so
 * nothing is computed afresh and a right is refused where it always is (the precedent is ExamHandIn). The whole reading
 * is one transaction, consistent and read only: the FEC, the base and the states say the same instant. The PDFs are
 * laid out there and printed later (PdfDeferral), so the transaction lasts seconds.
 *
 * A module the mission closes is asked nothing and named nowhere (TakeAwayScope). A state that has nothing to say in
 * this dossier is « absent », one that fails is « missing »: LISEZ-MOI tells both.
 */
final readonly class TakeAwayReader
{
    /** A SET TRANSACTION inside a transaction (MySQL and MariaDB): the caller already opened one, a test's. */
    private const int TRANSACTION_OPEN = 1568;

    /** Where the filings of the social portal go. */
    private const string FILINGS = 'paie/DSN/';

    public function __construct(
        private Connection $connection,
        private DossierContext $context,
        private TokenStorageInterface $tokens,
        private AuthorizationCheckerInterface $authorization,
        private MissionModuleAccess $missions,
        private HttpKernelInterface $kernel,
        private UrlGeneratorInterface $urls,
        private PdfDeferral $deferral,
        private TakeAwayBase $base,
        private TakeAwayTrail $trail,
        private TakeAwayEReporting $eReporting,
        private DossierFiles $files,
        private ExerciseRepository $exercises,
        private EntryRepository $entries,
        private DocumentRepository $documents,
        private SalesDocumentRepository $sales,
        private MonthlyPayslipRepository $payslips,
        private SocialFilingRepository $socialFilings,
        private SqlQueryRepository $queries,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param \Closure(): (string|null) $refusal asked in the name of the person: the sentence that refuses them, or null
     *
     * @return TakeAwayPlan|string the plan, or the refusal
     *
     * @throws DbalException when the database fails: a consistent reading does not go on after it
     */
    public function read(Dossier $dossier, User $person, string $directory, \DateTimeImmutable $now, \Closure $refusal): TakeAwayPlan|string
    {
        $before = $this->tokens->getToken();
        $this->tokens->setToken(new UsernamePasswordToken($person, 'main', $person->getRoles()));
        try {
            $refused = $refusal();
            if (null !== $refused) {
                return $refused;
            }

            return $this->atOneInstant(fn (): TakeAwayPlan => $this->context->within($dossier, function () use ($dossier, $person, $directory, $now): TakeAwayPlan {
                $plan = new TakeAwayPlan($directory, $dossier->getName(), $person->getDisplayName(), $now, $dossier->getDossierDate());
                $this->deferral->during($plan->keepPage(...), function () use ($dossier, $plan): void {
                    $this->gather($dossier, $plan);
                });

                return $plan;
            }));
        } finally {
            $this->tokens->setToken($before);
        }
    }

    private function gather(Dossier $dossier, TakeAwayPlan $plan): void
    {
        $scope = TakeAwayScope::of($dossier, $this->missions, $this->authorization);
        $this->base->write($plan->reserve('base/dossier.sqlite', 'La base de données du dossier', 'base'), $dossier, $scope);
        $this->exercisesOf($dossier, $plan, $scope);
        $this->statesAtDate($dossier, $plan, $scope);
        if ($scope->opens(MissionModule::Payroll)) {
            $this->payroll($dossier, $plan);
        }
        if ($scope->opens(MissionModule::Sales)) {
            $this->invoices($dossier, $plan);
        }
        if ($scope->opens(MissionModule::Documents)) {
            $this->pieces($dossier, $plan);
        }
        foreach ($this->queries->findAllByTitle() as $query) {
            $path = $plan->place('requetes/', self::slug($query->getTitle(), 'requete'), 'sql');
            $plan->add($path, $query->getTitle(), 'requete', '-- '.$query->getTitle()."\n".rtrim($query->getText())."\n");
            $plan->contents['requetes'][] = ['fichier' => $path, 'titre' => $query->getTitle()];
        }
        $plan->add('piste-audit.xlsx', 'La piste d’audit', 'piste', TableExport::xlsx($this->trail->table($dossier, $scope, $this->documents->findAllInDossier($dossier))));
    }

    /** The FEC and the four editions, once per exercise. */
    private function exercisesOf(Dossier $dossier, TakeAwayPlan $plan, TakeAwayScope $scope): void
    {
        foreach ($this->exercises->findByDossier($dossier) as $exercise) {
            $code = $exercise->getCode();
            $slug = self::slug($code, 'exercice');
            $count = $this->entries->countInExercise($exercise);
            $fec = null;
            if ($scope->opens(MissionModule::Closing) && 0 === $count['validated']) {
                $plan->absent[] = \sprintf('FEC de l’exercice %s : aucune écriture validée.', $code);
            } elseif (0 < $count['validated']) {
                $answer = $this->ask($dossier, $plan, 'FEC de l’exercice '.$code, 'app_closing_fec_download', ['exercise' => $code]);
                if (null !== $answer) {
                    $fec = $plan->place('fec/', pathinfo(self::nameOf($answer), \PATHINFO_FILENAME), 'txt');
                    $plan->add($fec, 'FEC de l’exercice '.$code, 'fec', (string) $answer->getContent());
                }
            }
            $plan->contents['exercices'][] = ['code' => $code, 'debut' => $exercise->getStartsOn()->format('Y-m-d'), 'fin' => $exercise->getEndsOn()->format('Y-m-d'), 'fec' => $fec, 'clos' => $exercise->isClosed()];
            if (!$scope->opens(MissionModule::Accounting)) {
                continue;
            }
            if (0 === $count['all']) {
                $plan->absent[] = \sprintf('Journaux, grand livre et balances de l’exercice %s : aucune écriture.', $code);
                continue;
            }
            $window = ['from' => $exercise->getStartsOn()->format('Y-m-d'), 'to' => $exercise->getEndsOn()->format('Y-m-d')];
            foreach (['journals' => ['journaux', 'Journaux'], 'general_ledger' => ['grand-livre', 'Grand livre'], 'trial_balance' => ['balance-generale', 'Balance générale'], 'third_party_balance' => ['balance-des-tiers', 'Balance des tiers']] as $edition => [$name, $label]) {
                $label .= ' '.$code;
                $this->state($dossier, $plan, $name.'-'.$slug, $label, 'app_accounting_edition_'.$edition.'_pdf', $window);
                $this->state($dossier, $plan, $name.'-'.$slug, $label, 'app_accounting_edition_'.$edition.'_export', $window + ['format' => 'xlsx']);
            }
        }
    }

    /** The states read at the dossier's date. */
    private function statesAtDate(Dossier $dossier, TakeAwayPlan $plan, TakeAwayScope $scope): void
    {
        if ($scope->opens(MissionModule::Accounting)) {
            foreach (['clients' => [], 'fournisseurs' => ['kind' => 'supplier']] as $side => $kind) {
                $this->state($dossier, $plan, 'balance-agee-'.$side, 'Balance âgée des '.$side, 'app_accounting_edition_aged_balance_pdf', $kind);
                $this->state($dossier, $plan, 'balance-agee-'.$side, 'Balance âgée des '.$side, 'app_accounting_edition_aged_balance_export', $kind + ['format' => 'xlsx']);
            }
        }
        foreach (['clients' => ['sales', MissionModule::Sales], 'fournisseurs' => ['purchases', MissionModule::Purchases]] as $side => [$value, $module]) {
            if ($scope->opens($module)) {
                $this->state($dossier, $plan, 'echeancier-'.$side, 'Échéancier des '.$side, 'app_due_schedule_export', ['side' => $value, 'format' => 'xlsx']);
            }
        }
        if ($scope->opens(MissionModule::Closing)) {
            $this->state($dossier, $plan, 'comptes-annuels', 'Comptes annuels', 'app_closing_statements_pdf', []);
            foreach (['balance-sheet' => ['bilan', 'Bilan'], 'income' => ['compte-de-resultat', 'Compte de résultat'], 'intermediate' => ['soldes-intermediaires-de-gestion', 'Soldes intermédiaires de gestion']] as $table => [$name, $label]) {
                $this->state($dossier, $plan, $name, $label, 'app_closing_statements_export', ['table' => $table, 'format' => 'xlsx']);
            }
        }
        if ($scope->opensAssets()) {
            $this->state($dossier, $plan, 'immobilisations', 'État des immobilisations', 'app_assets_statement_pdf', []);
            $this->state($dossier, $plan, 'immobilisations', 'État des immobilisations', 'app_assets_statement_export', ['format' => 'xlsx']);
        }
        if ($scope->opensEReporting()) {
            // No screen exports them: read here, within what its screens show (step 15.2). Nothing said when there are none.
            foreach (['tickets-z' => ['Tickets Z de la caisse', $this->eReporting->tills($dossier)], 'e-reporting' => ['E-reporting transmis', $this->eReporting->filings($dossier)]] as $name => [$label, $table]) {
                if (null !== $table) {
                    $plan->add($plan->place('etats/', $name, 'xlsx'), $label.' (tableur)', 'etat', TableExport::xlsx($table));
                }
            }
        }
    }

    /** The livre de paie of each month, then every validated payslip, then what the social portal accepted. */
    private function payroll(Dossier $dossier, TakeAwayPlan $plan): void
    {
        $months = array_reverse($this->payslips->findValidatedMonthsOf($dossier));
        if ([] === $months) {
            $plan->absent[] = 'Livre de paie et bulletins : aucun bulletin validé.';
        }
        foreach ($months as $month) {
            $code = $month->format('Y-m');
            $this->state($dossier, $plan, 'livre-de-paie-'.$code, 'Livre de paie de '.FrenchFormat::period($month), 'app_payroll_edition_pdf', ['view' => 'book', 'month' => $code]);
            foreach ($this->payslips->findValidatedOfMonth($dossier, $month) as $payslip) {
                $employee = $payslip->getEmployee();
                $number = $employee->getRegistrationNumber();
                $this->file($dossier, $plan, 'paie/', $code.'-'.self::slug($number.' '.$employee->getFullName(), 'salarie'), 'Bulletin de paie '.$number.', '.FrenchFormat::period($month), 'bulletin', 'app_payroll_employee_payslip_pdf', ['number' => $number, 'month' => $code]);
            }
        }
        $this->socialFilings($dossier, $plan);
    }

    /**
     * Each filing the social portal accepted (lot 13, step 13.5), replaced ones included: its receipt, its technical file
     * under its own name, the attestation of an end of contract. A dossier without any says nothing of it.
     */
    private function socialFilings(Dossier $dossier, TakeAwayPlan $plan): void
    {
        foreach (($this->socialFilings->findHeads([$dossier])[(int) $dossier->getId()] ?? null)->filings ?? [] as $filing) {
            if (!$filing->accepted) {
                continue;
            }
            $number = ['number' => $filing->number];
            $what = SocialFilingNature::Monthly === $filing->nature ? 'DSN '.FrenchFormat::ofPeriod($filing->periodStart) : $filing->nature->label().' '.$filing->employeeNumber;
            $this->file($dossier, $plan, self::FILINGS, $filing->number.'-accuse', \sprintf('Accusé de dépôt %s, %s', $filing->number, $what), 'dsn', 'app_social_portal_filing_pdf', $number);
            if (SocialFilingNature::ContractEnd === $filing->nature) {
                $this->file($dossier, $plan, self::FILINGS, $filing->number.'-attestation', \sprintf('Attestation France Travail %s, salarié %s', $filing->number, $filing->employeeNumber), 'dsn', 'app_social_portal_filing_attestation', $number);
            }
            $label = \sprintf('Fichier technique simulé %s, %s', $filing->number, $what);
            $answer = $this->ask($dossier, $plan, $label, 'app_social_portal_filing_download', $number);
            if (null !== $answer) {
                $plan->add($plan->place(self::FILINGS, pathinfo(self::nameOf($answer), \PATHINFO_FILENAME), 'txt'), $label, 'dsn', (string) $answer->getContent());
            }
        }
    }

    private function invoices(Dossier $dossier, TakeAwayPlan $plan): void
    {
        $types = array_values(array_filter(SalesDocumentType::cases(), static fn (SalesDocumentType $type): bool => $type->isInvoicing() && !$type->isPurchase()));
        foreach (array_reverse($this->sales->findOfTypes($dossier, $types)) as $document) {
            if ($document->isDraft()) {
                continue;
            }
            $number = (string) $document->getNumber();
            $this->file($dossier, $plan, 'ventes/', self::slug($number, 'facture'), $document->getType()->label().' '.$number, 'facture', 'app_sales_document_pdf', ['side' => 'sales', 'id' => $document->getId()]);
        }
    }

    /** The pièces that have arrived - a template's own inbox shows those to come too, its archive does not. */
    private function pieces(Dossier $dossier, TakeAwayPlan $plan): void
    {
        foreach (array_reverse($this->documents->findByDossier($dossier)) as $piece) {
            if ($piece->getReceivedOn() > $dossier->getDossierDate()) {
                continue;
            }
            $name = self::slug(implode(' ', array_filter([$piece->getNumber() ?? $piece->getType()->label().' '.$piece->getReceivedOn()->format('Y-m-d'), $piece->getThirdParty()?->getName()])), 'piece');
            $extension = strtolower(pathinfo($piece->getFileKey(), \PATHINFO_EXTENSION)) ?: 'pdf';
            $label = \sprintf('%s %s', $piece->getType()->label(), $piece->getNumber() ?? 'reçu le '.FrenchFormat::date($piece->getReceivedOn()));
            $path = $plan->place('pieces/', $name, $extension);
            try {
                $plan->copy($path, $this->files->readStream((int) $dossier->getId(), $piece->getFileKey()));
            } catch (\Throwable $error) {
                $this->failed($plan, $label, $error);
                $path = null;
            }
            if (null !== $path) {
                $plan->reserve($path, $label, 'piece');
            }
            $plan->contents['pieces'][] = self::pieceRow($piece, $path);
        }
    }

    /** @return array<string, string|int|null> what the archive's own page will say of a pièce */
    private static function pieceRow(Document $piece, ?string $path): array
    {
        return [
            'fichier' => $path,
            'nature' => $piece->getType()->label(),
            'numero' => $piece->getNumber(),
            'tiers' => $piece->getThirdParty()?->getCode(),
            'date' => $piece->getDocumentDate()?->format('Y-m-d'),
            'echeance' => $piece->getDueDate()?->format('Y-m-d'),
            'recue_le' => $piece->getReceivedOn()->format('Y-m-d'),
            'etat' => $piece->getState()->label(),
            'total_ttc' => null === $piece->getTotalIncludingTax() ? null : SqlProjection::euros($piece->getTotalIncludingTax()),
            'ecriture_id' => $piece->getEntry()?->getId(),
        ];
    }

    /** @param array<string, string|int|null> $parameters */
    private function state(Dossier $dossier, TakeAwayPlan $plan, string $name, string $label, string $route, array $parameters): void
    {
        $this->file($dossier, $plan, 'etats/', $name, $label.('xlsx' === ($parameters['format'] ?? null) ? ' (tableur)' : ' (PDF)'), 'etat', $route, $parameters);
    }

    /** @param array<string, string|int|null> $parameters */
    private function file(Dossier $dossier, TakeAwayPlan $plan, string $folder, string $name, string $label, string $kind, string $route, array $parameters): void
    {
        $body = $this->ask($dossier, $plan, $label, $route, $parameters)?->getContent();
        if (null === $body || false === $body) {
            return;
        }
        $page = PdfDeferral::kept($body);
        if (null !== $page) {
            $plan->reserve($plan->place($folder, $name, 'pdf'), $label, $kind, $page);
        } else {
            $plan->add($plan->place($folder, $name, 'xlsx' === ($parameters['format'] ?? null) ? 'xlsx' : 'pdf'), $label, $kind, $body);
        }
    }

    /**
     * What a screen of the dossier answers the person, null when it has nothing for them - said in the plan, but for
     * a screen the mission closes.
     *
     * @param array<string, string|int|null> $parameters
     */
    private function ask(Dossier $dossier, TakeAwayPlan $plan, string $label, string $route, array $parameters): ?Response
    {
        $address = $this->urls->generate($route, ['dossier' => $dossier->getId()] + $parameters);
        if (!$this->missions->allowsPath($dossier, $address)) {
            return null;
        }
        // A session of its own, in memory: a screen may leave a message in it, and the token storage may ask for it.
        $request = Request::create($address);
        $request->setSession(new Session(new MockArraySessionStorage()));
        try {
            $response = $this->kernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);
        } catch (DbalException $error) {
            throw $error;
        } catch (NotFoundHttpException|AccessDeniedHttpException|AccessDeniedException) {
            $plan->absent[] = $label.' : rien à éditer dans ce dossier à sa date.';

            return null;
        } catch (\Throwable $error) {
            $this->failed($plan, $label, $error);

            return null;
        }
        if ($response->isRedirection()) {
            $plan->absent[] = $label.' : trop long pour être imprimé, voir le tableur.';

            return null;
        }
        if (!$response->isOk()) {
            $this->failed($plan, $label, new \RuntimeException('Status '.$response->getStatusCode()));

            return null;
        }

        return $response;
    }

    private function failed(TakeAwayPlan $plan, string $label, \Throwable $error): void
    {
        $this->logger->error('Take away, « {label} »: {message}', ['label' => $label, 'message' => $error->getMessage(), 'exception' => $error]);
        $plan->missing[] = $label;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function atOneInstant(\Closure $work): mixed
    {
        try {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        } catch (DriverException $error) {
            if (self::TRANSACTION_OPEN !== $error->getCode()) {
                throw $error;
            }
        }
        $this->connection->beginTransaction();
        try {
            return $work();
        } finally {
            $this->connection->rollBack();
        }
    }

    private static function nameOf(Response $response): string
    {
        return 1 === preg_match('/filename="?([A-Za-z0-9._-]+)"?/', (string) $response->headers->get('Content-Disposition'), $match) ? $match[1] : 'fec.txt';
    }

    /** A name every system takes: ASCII, no space, no accent, never too long. */
    private static function slug(string $text, string $default): string
    {
        $slug = trim(substr((new AsciiSlugger('fr'))->slug($text)->lower()->toString(), 0, 80), '-');

        return '' === $slug ? $default : $slug;
    }
}
