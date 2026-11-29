<?php

declare(strict_types=1);

namespace App\Controller\Closing;

use App\Entity\Dossier\Dossier;
use App\Service\Accounting\Edition\AccountRange;
use App\Service\Accounting\Edition\Editions;
use App\Service\Accounting\Edition\TrialBalanceEdition;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Assets\Statement\FixedAssetStatements;
use App\Service\Closing\Statements\FinancialStatementsReader;
use App\Service\Closing\Statements\StatementExports;
use App\Service\Closing\Statements\StatementsReading;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Export\ExportFormat;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Pdf\PdfRenderer;
use App\Service\Shared\QueryValue;
use App\Service\Shared\ReturnPath;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Immobilisations et clôture › États financiers (step 3.6, gabarit R; design-ux.md § 3.2 « Bilan,
 * Compte de résultat, Annexe »): the balance sheet, the income statement, the intermediate management
 * balances, the trial balance after the inventory and a simplified annexe, of the exercise of the
 * dossier's date drawn up on that date, with the previous exercise beside it when it carries entries.
 * A post leads to its accounts, an account to its consultation (the entries). « Aperçu PDF » prints
 * them all (« plaquette »). A reading: whoever opens the dossier, every profile, as the editions.
 */
#[Route('/d/{dossier}/closing/statements', requirements: ['dossier' => '\d+'])]
final class FinancialStatementsController extends AbstractController
{
    private const array VIEWS = [
        'balance_sheet' => 'Bilan',
        'income' => 'Compte de résultat',
        'intermediate' => 'Soldes intermédiaires de gestion',
        'trial_balance' => 'Balance après inventaire',
        'annex' => 'Annexe',
    ];

    #[Route('', name: 'app_closing_statements', methods: ['GET'])]
    public function balanceSheet(Dossier $dossier, Request $request, FinancialStatementsReader $reader): Response
    {
        return $this->view('balance_sheet', $dossier, $request, $reader);
    }

    #[Route('/income', name: 'app_closing_statements_income', methods: ['GET'])]
    public function income(Dossier $dossier, Request $request, FinancialStatementsReader $reader): Response
    {
        return $this->view('income', $dossier, $request, $reader);
    }

    #[Route('/intermediate', name: 'app_closing_statements_intermediate', methods: ['GET'])]
    public function intermediate(Dossier $dossier, Request $request, FinancialStatementsReader $reader): Response
    {
        return $this->view('intermediate', $dossier, $request, $reader);
    }

    #[Route('/trial-balance', name: 'app_closing_statements_trial_balance', methods: ['GET'])]
    public function trialBalance(Dossier $dossier, Request $request, FinancialStatementsReader $reader, Editions $editions, TrialBalanceEdition $balances): Response
    {
        return $this->view('trial_balance', $dossier, $request, $reader, fn (StatementsReading $reading, EntryScope $scope): array => $this->balance($dossier, $reading, $scope, $editions, $balances));
    }

    #[Route('/annex', name: 'app_closing_statements_annex', methods: ['GET'])]
    public function annex(Dossier $dossier, Request $request, FinancialStatementsReader $reader, FixedAssetStatements $assets, AssistanceLevels $levels): Response
    {
        return $this->view('annex', $dossier, $request, $reader, fn (): array => $this->assets($dossier, $assets, $levels));
    }

    /** A post of a statement and its accounts, each leading to its consultation (« du poste aux comptes »). */
    #[Route('/posts/{code}', name: 'app_closing_statements_post', requirements: ['code' => '[A-Z]{2}'], methods: ['GET'])]
    public function post(Dossier $dossier, string $code, Request $request, FinancialStatementsReader $reader): Response
    {
        $scope = self::scope($request);
        $reading = $reader->read($dossier, $scope);
        $post = $reading->report?->post($code) ?? throw new NotFoundHttpException('No such post.');

        return $this->render('closing/statements/post.html.twig', [
            'dossier' => $dossier,
            'reading' => $reading,
            'scope' => $scope,
            'statements_view' => null,
            'post' => $post,
            'back' => ReturnPath::of(QueryValue::trimmed($request, 'return'), (int) $dossier->getId()) ?? $this->generateUrl('app_closing_statements', ['dossier' => $dossier->getId()]),
            'here' => ReturnPath::here($request->getPathInfo(), (string) $request->getQueryString()),
        ]);
    }

    /** A statement for the spreadsheet (step 5.7): the balance sheet, the income statement or the intermediate balances. */
    #[Route('/{table}.{format}', name: 'app_closing_statements_export', requirements: ['table' => 'balance-sheet|income|intermediate', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, string $table, string $format, Request $request, FinancialStatementsReader $reader): Response
    {
        $reading = $reader->read($dossier, self::scope($request));
        if (!$reading->isAvailable()) {
            throw new NotFoundHttpException((string) $reading->unavailable);
        }
        $export = StatementExports::table($table, $reading);

        return TableExport::response($export, ExportFormat::from($format), $export->name.' '.$dossier->getName());
    }

    /** The « plaquette »: every statement and the annexe in one PDF, A4 portrait. */
    #[Route('.pdf', name: 'app_closing_statements_pdf', methods: ['GET'])]
    public function pdf(Dossier $dossier, Request $request, FinancialStatementsReader $reader, Editions $editions, TrialBalanceEdition $balances, FixedAssetStatements $assets, AssistanceLevels $levels, PdfRenderer $renderer): Response
    {
        $scope = self::scope($request);
        $reading = $reader->read($dossier, $scope);
        if (!$reading->isAvailable()) {
            throw new NotFoundHttpException((string) $reading->unavailable);
        }
        $file = (new AsciiSlugger('fr'))->slug('comptes annuels '.$dossier->getName().' '.$reading->at()->format('Y-m-d'))->lower()->toString().'.pdf';

        return new Response($renderer->renderTemplate('closing/statements/pdf.html.twig', [
            'dossier' => $dossier,
            'reading' => $reading,
            'scope' => $scope,
            'pdf' => true,
            ...$this->balance($dossier, $reading, $scope, $editions, $balances),
            ...$this->assets($dossier, $assets, $levels),
            'report_header' => [
                'company' => $dossier->getCompany()->getName(),
                'title' => 'Comptes annuels',
                'fiscalYear' => 'Exercice '.$reading->exercise()->getCode(),
                'period' => 'Du '.FrenchFormat::date($reading->exercise()->getStartsOn()).' au '.FrenchFormat::date($reading->at()).' · '.Editions::scope($scope),
                'dossierDate' => $dossier->getDossierDate(),
                'student' => Editions::student($dossier),
            ],
        ]), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $file),
        ]);
    }

    /** @param (\Closure(StatementsReading, EntryScope): array<string, mixed>)|null $more */
    private function view(string $view, Dossier $dossier, Request $request, FinancialStatementsReader $reader, ?\Closure $more = null): Response
    {
        $scope = self::scope($request);
        $reading = $reader->read($dossier, $scope);

        return $this->render('closing/statements/'.$view.'.html.twig', [
            'dossier' => $dossier,
            'reading' => $reading,
            'scope' => $scope,
            'statements_view' => $view,
            'views' => self::VIEWS,
            'here' => ReturnPath::here($request->getPathInfo(), (string) $request->getQueryString()),
            ...(null !== $more && $reading->isAvailable() ? $more($reading, $scope) : []),
        ]);
    }

    /** @return array<string, mixed> the trial balance after the inventory: the whole plan over the exercise up to the day the statements are drawn up */
    private function balance(Dossier $dossier, StatementsReading $reading, EntryScope $scope, Editions $editions, TrialBalanceEdition $balances): array
    {
        $window = $editions->window($dossier, $reading->exercise()->getStartsOn()->format('Y-m-d'), $reading->at()->format('Y-m-d'));

        return ['window' => $window, 'report' => $balances->read($dossier, $window, $scope, AccountRange::read('', ''))];
    }

    /** @return array<string, mixed> the fixed assets of the annexe, the depreciation shown only to whoever the plan is calculated for */
    private function assets(Dossier $dossier, FixedAssetStatements $assets, AssistanceLevels $levels): array
    {
        return [
            'fixed_assets' => $assets->at($dossier),
            'calculates' => Assistance::at($levels->for($dossier))->calculatesDepreciationPlan($this->isGranted('ROLE_TEACHER')),
        ];
    }

    /** Brouillard included by default, as the editions; `scope=validated` for the validated entries only. */
    private static function scope(Request $request): EntryScope
    {
        return EntryScope::Validated->value === QueryValue::trimmed($request, 'scope') ? EntryScope::Validated : EntryScope::WithDrafts;
    }
}
