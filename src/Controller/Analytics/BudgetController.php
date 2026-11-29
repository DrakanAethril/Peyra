<?php

declare(strict_types=1);

namespace App\Controller\Analytics;

use App\Entity\Analytics\Budget;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Analytics\BudgetCashLine;
use App\Repository\Analytics\BudgetRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Analytics\Budgets\BudgetActuals;
use App\Service\Analytics\Budgets\BudgetFinanceReports;
use App\Service\Analytics\Budgets\BudgetReader;
use App\Service\Analytics\Budgets\BudgetReports;
use App\Service\Analytics\Budgets\Budgets;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Export\ExportFormat;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\Money;
use App\Service\Shared\PostValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Pilotage › Budgets (lot 5, step 5.3; gabarit G, « Enregistrer » F10): the dossier's budgets, then a
 * budget in three steps - « Prévision des ventes » (its months, the observed sales: least squares,
 * moving averages, seasonal coefficients, forecasts), « Ventes et production » (each product's
 * price, quantities sold and stocks wanted, month by month: the budgets of sales and production) and
 * « Approvisionnements » (each material's supply hypotheses: needs, the Wilson model, deliveries at
 * constant quantity, purchases). The tables are worked out at each display (BudgetReader), each
 * with its calculation, each exported; at « Aucun filet » a student fills them and the teacher reads
 * the tool's figures beside theirs. Read with ANALYTICS_READ, changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/budgets', requirements: ['dossier' => '\d+'])]
final class BudgetController extends AbstractController
{
    public function __construct(private readonly BudgetActuals $actuals)
    {
    }

    /** Empty product or material rows offered under the saved ones. */
    private const int NEW_ROWS = 2;

    #[Route('', name: 'app_budgets', methods: ['GET'])]
    public function index(Dossier $dossier, BudgetRepository $budgets): Response
    {
        $this->read($dossier);

        return $this->render('budgets/index.html.twig', [
            'dossier' => $dossier,
            'budgets' => $budgets->findBy(['dossier' => $dossier], ['firstMonth' => 'DESC', 'label' => 'ASC']),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ]);
    }

    #[Route('/new', name: 'app_budgets_new', methods: ['GET', 'POST'])]
    public function new(Dossier $dossier, Request $request, Budgets $budgets, #[CurrentUser] User $me): Response
    {
        $this->enter($dossier, $request, 'budget-new-'.$dossier->getId());
        $next = $dossier->getDossierDate()->modify('first day of next month');
        $values = ['label' => '', 'firstMonth' => $next->format('Y-m-d'), 'months' => '12'];
        $errors = [];
        if ($request->isMethod('POST')) {
            $values = ['label' => PostValue::trimmed($request, 'label'), 'firstMonth' => PostValue::trimmed($request, 'firstMonth'), 'months' => PostValue::trimmed($request, 'months')];
            $created = $budgets->create($dossier, $values['label'], $values['firstMonth'], $values['months'], $me);
            if (null !== $created['budget']) {
                $this->addFlash('status', 'Budget créé : saisissez les ventes observées, ou passez aux ventes et à la production.');

                return $this->redirectToRoute('app_budgets_forecast', ['dossier' => $dossier->getId(), 'budget' => $created['budget']->getId()]);
            }
            $errors = $created['errors'];
        }

        return $this->render('budgets/new.html.twig', [
            'dossier' => $dossier,
            'values' => $values,
            'errors' => $errors,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{budget}', name: 'app_budgets_forecast', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function forecast(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('forecast', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}/sales', name: 'app_budgets_sales', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function sales(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('sales', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}/supply', name: 'app_budgets_supply', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function supply(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('supply', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}/cash', name: 'app_budgets_cash', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function cash(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('cash', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}/statements', name: 'app_budgets_statements', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function statements(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('statements', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}/variances', name: 'app_budgets_variances', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function variances(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('variances', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}/actual', name: 'app_budgets_actual', requirements: ['budget' => '\d+'], methods: ['GET'])]
    public function actual(Dossier $dossier, int $budget, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('actual', $dossier, $this->budget($budgets, $budget), $reader, $levels, null, []);
    }

    #[Route('/{budget}', name: 'app_budgets_save', requirements: ['budget' => '\d+'], methods: ['POST'])]
    public function save(Dossier $dossier, int $budget, Request $request, BudgetRepository $budgets, BudgetReader $reader, AssistanceLevels $levels, Budgets $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->budget($budgets, $budget);
        $this->enter($dossier, $request, 'budget-'.$budget);
        $step = self::step(PostValue::trimmed($request, 'step'));
        $comment = PostValue::trimmed($request, 'comment');
        if ('forecast' === $step) {
            $form = [
                'fields' => ['label' => PostValue::trimmed($request, 'label'), 'firstMonth' => PostValue::trimmed($request, 'firstMonth'), 'months' => PostValue::trimmed($request, 'months'), 'comment' => $comment],
                'forecast' => [
                    'firstYear' => PostValue::trimmed($request, 'firstYear'),
                    'seasons' => PostValue::trimmed($request, 'seasons'),
                    'basis' => PostValue::trimmed($request, 'basis'),
                    'observations' => PostValue::trimmed($request, 'observations'),
                    'horizon' => PostValue::trimmed($request, 'horizon'),
                ],
            ];
            $errors = $door->saveForecast($entity, $form['fields'], $form['forecast'], $me);
        } elseif ('sales' === $step) {
            $form = ['rows' => PostValue::rows($request, 'products'), 'comment' => $comment];
            $errors = $door->saveProducts($entity, $form['rows'], $comment, $me);
        } elseif ('supply' === $step) {
            $form = ['rows' => PostValue::rows($request, 'materials'), 'comment' => $comment];
            $errors = $door->saveMaterials($entity, $form['rows'], $comment, $me);
        } elseif ('cash' === $step) {
            $fields = ['vatRate' => PostValue::trimmed($request, 'vatRate')];
            foreach (['collection', 'payment'] as $kind) {
                for ($k = 0; $k < 3; ++$k) {
                    $fields[$kind.$k] = PostValue::trimmed($request, $kind.$k);
                }
            }
            $form = ['terms' => $fields, 'opening' => PostValue::stringsByKey($request, 'opening'), 'lines' => PostValue::stringsByKey($request, 'lines'), 'rows' => PostValue::rows($request, 'investments'), 'comment' => $comment];
            $errors = $door->saveCash($entity, $form['terms'], $form['opening'], $form['lines'], $form['rows'], $comment, $me);
        } elseif ('statements' === $step) {
            $form = ['costs' => PostValue::stringsByKey($request, 'costs'), 'taxRate' => PostValue::trimmed($request, 'taxRate'), 'comment' => $comment];
            $errors = $door->saveStatements($entity, $form['costs'], $form['taxRate'], $comment, $me);
        } elseif ('variances' === $step) {
            $form = ['months' => PostValue::trimmed($request, 'months'), 'actuals' => PostValue::rows($request, 'actuals'), 'article' => PostValue::trimmed($request, 'article'), 'production' => PostValue::trimmed($request, 'production'), 'rows' => PostValue::rows($request, 'elements'), 'comment' => $comment];
            $errors = $door->saveVariances($entity, $form['months'], $form['actuals'], $form['article'], $form['production'], $form['rows'], $comment, $me);
        } else {
            $form = ['sections' => PostValue::stringsByKey($request, 'sections'), 'comment' => $comment];
            $errors = $door->saveTracking($entity, $form['sections'], $comment, $me);
        }
        if ([] !== $errors) {
            return $this->page($step, $dossier, $entity, $reader, $levels, $form, $errors);
        }
        $this->addFlash('status', 'Hypothèses enregistrées : les tableaux sont recalculés.');

        return $this->redirectToRoute('app_budgets_'.$step, ['dossier' => $dossier->getId(), 'budget' => $budget]);
    }

    #[Route('/{budget}/answers', name: 'app_budgets_answers', requirements: ['budget' => '\d+'], methods: ['POST'])]
    public function answers(Dossier $dossier, int $budget, Request $request, BudgetRepository $budgets, BudgetReader $reader, Budgets $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->budget($budgets, $budget);
        $this->enter($dossier, $request, 'budget-'.$budget);
        $calculation = $reader->calculate($entity);
        $typed = [];
        foreach (PostValue::stringsByKey($request, 'answers') as $cell => $cents) {
            $typed[$cell] = 1 === preg_match('/^-?\d{1,15}$/', $cents) ? (int) $cents : null;
        }
        $cells = [
            ...$calculation['forecast']?->cells() ?? [],
            ...$calculation['plan']?->cells() ?? [],
            ...$calculation['cash']?->cells() ?? [],
            ...$calculation['statements']?->cells() ?? [],
            ...$calculation['sales']?->cells() ?? [],
            ...$calculation['costs']?->cells() ?? [],
        ];
        $door->saveAnswers($entity, [...$entity->getAnswers(), ...$typed], array_keys($cells), $me);
        $this->addFlash('status', 'Tableaux enregistrés.');

        return $this->redirectToRoute('app_budgets_'.self::step(PostValue::trimmed($request, 'step')), ['dossier' => $dossier->getId(), 'budget' => $budget]);
    }

    #[Route('/{budget}/delete', name: 'app_budgets_delete', requirements: ['budget' => '\d+'], methods: ['POST'])]
    public function delete(Dossier $dossier, int $budget, Request $request, BudgetRepository $budgets, Budgets $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->budget($budgets, $budget);
        $this->enter($dossier, $request, 'budget-'.$budget);
        $door->delete($entity, $me);
        $this->addFlash('status', 'Budget supprimé.');

        return $this->redirectToRoute('app_budgets', ['dossier' => $dossier->getId()]);
    }

    #[Route('/{budget}/{table}.{format}', name: 'app_budgets_export', requirements: ['budget' => '\d+', 'table' => 'series|coefficients|forecast|sales|production|needs|wilson|supply|deliveries|investments|vat|cash|income|balance|turnover|margin|costs|actual', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, int $budget, string $table, string $format, BudgetRepository $budgets, BudgetReader $reader, BudgetActuals $actuals, AssistanceLevels $levels): Response
    {
        $this->read($dossier);
        $entity = $this->budget($budgets, $budget);
        // At « Aucun filet » a student finds the figures: the export would write what the screen keeps back
        // (review 5.8). « Réalisé » has nothing to find.
        if ('actual' !== $table && $this->fills($dossier, $levels)) {
            throw new NotFoundHttpException();
        }
        $calculation = $reader->calculate($entity);
        $shown = self::shown(false, $entity);
        if (\in_array($table, BudgetReports::FORECAST_TABLES, true)) {
            $export = BudgetReports::forecast($table, $calculation['forecast'] ?? throw new NotFoundHttpException(), $shown);
        } elseif (\in_array($table, ['investments', 'vat', 'cash'], true)) {
            $export = BudgetFinanceReports::cash($table, $calculation['cash'] ?? throw new NotFoundHttpException(), $shown);
        } elseif (\in_array($table, ['income', 'balance'], true)) {
            $export = BudgetFinanceReports::statements($table, $calculation['statements'] ?? throw new NotFoundHttpException(), $shown);
        } elseif (\in_array($table, ['turnover', 'margin'], true)) {
            $export = BudgetFinanceReports::sales($table, $calculation['sales'] ?? throw new NotFoundHttpException(), $shown);
        } elseif ('costs' === $table) {
            $export = BudgetFinanceReports::costs($calculation['costs'] ?? throw new NotFoundHttpException(), $shown);
        } elseif ('actual' === $table) {
            $tracking = $actuals->read($entity, $calculation['statements'] ?? throw new NotFoundHttpException(), $calculation['cash'] ?? throw new NotFoundHttpException(), $calculation['plan'] ?? throw new NotFoundHttpException(), $dossier->getDossierDate());
            $export = BudgetFinanceReports::actual($tracking, $calculation['plan']->months);
        } else {
            $export = BudgetReports::plan($table, $calculation['plan'] ?? throw new NotFoundHttpException(), $shown);
        }

        return TableExport::response($export, ExportFormat::from($format), $export->name.' '.$entity->getLabel());
    }

    /**
     * @param array<string, mixed>|null $form   what was posted, drawn again with its errors
     * @param array<string, string>     $errors
     */
    private function page(string $step, Dossier $dossier, Budget $budget, BudgetReader $reader, AssistanceLevels $levels, ?array $form, array $errors): Response
    {
        $calculation = $reader->calculate($budget);
        $tracking = null;
        if ('actual' === $step && null !== $calculation['statements'] && null !== $calculation['cash'] && null !== $calculation['plan']) {
            $tracking = $this->actuals->read($budget, $calculation['statements'], $calculation['cash'], $calculation['plan'], $dossier->getDossierDate());
        }
        $fill = $this->fills($dossier, $levels);
        $months = [];
        for ($m = 0; $m < $budget->getMonths(); ++$m) {
            $months[] = $budget->getFirstMonth()->modify('+'.$m.' month');
        }
        $forecast = $budget->getForecast();

        return $this->render('budgets/'.$step.'.html.twig', [
            'dossier' => $dossier,
            'budget' => $budget,
            'months' => $months,
            'form' => $form ?? [
                'fields' => ['label' => $budget->getLabel(), 'firstMonth' => $budget->getFirstMonth()->format('Y-m-d'), 'months' => (string) $budget->getMonths(), 'comment' => $budget->getComment()],
                'forecast' => [
                    'firstYear' => (string) $forecast['firstYear'],
                    'seasons' => (string) $forecast['seasons'],
                    'basis' => $forecast['basis'],
                    'observations' => implode("\n", array_map(static fn (string $value): string => str_replace('.', ',', $value), $forecast['observations'])),
                    'horizon' => (string) $forecast['horizon'],
                ],
                'rows' => match ($step) {
                    'supply' => self::materialRows($budget),
                    'cash' => self::investmentRows($budget),
                    'variances' => self::elementRows($budget),
                    default => self::productRows($budget),
                },
                ...self::financeForm($budget),
                'comment' => $budget->getComment(),
            ],
            'new_rows' => self::NEW_ROWS,
            'errors' => $errors,
            'forecast' => $calculation['forecast'],
            'forecast_refusal' => $calculation['forecastRefusal'],
            'plan' => $calculation['plan'],
            'plan_refusal' => $calculation['planRefusal'],
            'cash' => $calculation['cash'],
            'statements' => $calculation['statements'],
            'cash_refusal' => $calculation['cashRefusal'],
            'sales_variances' => $calculation['sales'],
            'cost_variances' => $calculation['costs'],
            'variances_refusal' => $calculation['variancesRefusal'],
            'tracking' => $tracking,
            'cash_lines' => BudgetCashLine::cases(),
            'sales_parts' => ['turnover' => BudgetFinanceReports::salesParts(false), 'margin' => BudgetFinanceReports::salesParts(true)],
            'fill' => $fill,
            'compare' => !$fill && [] !== $budget->getAnswers(),
            'answers' => array_map(static fn (int $cents): Money => Money::cents($cents), $budget->getAnswers()),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return list<array<string, string>> the saved products as the form's rows */
    private static function productRows(Budget $budget): array
    {
        $rows = [];
        foreach ($budget->getProducts() as $product) {
            $row = ['article' => $product['article'], 'price' => (string) $product['price'], 'initial' => self::text($product['initial']), 'materials' => $product['materials']];
            for ($m = 0; $m < $budget->getMonths(); ++$m) {
                $row['s'.$m] = self::text($product['sales'][$m] ?? '0');
                $row['f'.$m] = self::text($product['finals'][$m] ?? '0');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<array<string, string>> the saved materials as the form's rows */
    private static function materialRows(Budget $budget): array
    {
        return array_map(static fn (array $material): array => [
            'article' => $material['article'],
            'price' => (string) $material['price'],
            'initial' => self::text($material['initial']),
            'safety' => self::text($material['safety']),
            'delay' => (string) $material['delay'],
            'orderCost' => (string) $material['orderCost'],
            'rate' => self::text($material['rate']),
            'quantity' => self::text($material['quantity']),
        ], $budget->getMaterials());
    }

    /** @return list<array<string, string>> the saved investments as the form's rows */
    private static function investmentRows(Budget $budget): array
    {
        return array_map(static fn (array $row): array => ['label' => $row['label'], 'date' => $row['date'], 'amount' => (string) $row['amount'], 'years' => (string) $row['years']], $budget->getFinance()['investments']);
    }

    /** @return list<array<string, string>> the saved elements of the standard cost as the form's rows */
    private static function elementRows(Budget $budget): array
    {
        return array_map(static fn (array $row): array => [
            'label' => $row['label'],
            'kind' => $row['kind'],
            'stdQuantity' => self::text($row['stdQuantity']),
            'stdPrice' => (string) $row['stdPrice'],
            'actualQuantity' => self::text($row['actualQuantity']),
            'actualCost' => (string) $row['actualCost'],
            'fixed' => (string) $row['fixed'],
            'normal' => self::text($row['normal']),
        ], $budget->getVariances()['elements']);
    }

    /**
     * The saved hypotheses of the steps 4 to 7 as their forms' fields.
     *
     * @return array{terms: array<string, string>, opening: array<string, string>, lines: array<string, string>, costs: array<string, string>, taxRate: string, months: string, actuals: list<array<string, string>>, article: string, production: string, sections: array<string, string>}
     */
    private static function financeForm(Budget $budget): array
    {
        $finance = $budget->getFinance();
        $fields = ['vatRate' => self::text($finance['vatRate'])];
        foreach (['collection', 'payment'] as $kind) {
            for ($k = 0; $k < 3; ++$k) {
                $fields[$kind.$k] = self::text($finance[$kind][$k] ?? '');
            }
        }
        $lines = [];
        foreach ($finance['lines'] as $line => $amounts) {
            foreach ($amounts as $m => $cents) {
                $lines[$line.'.'.$m] = (string) $cents;
            }
        }
        $costs = [];
        foreach ($finance['unitCosts'] as $row) {
            $costs[$row['article']] = (string) $row['cost'];
        }
        $variances = $budget->getVariances();
        $sold = [];
        foreach ($variances['actuals'] as $row) {
            $sold[$row['article']] = $row;
        }
        $actuals = [];
        foreach ($budget->getProducts() as $product) {
            $row = $sold[$product['article']] ?? null;
            $actuals[] = ['article' => $product['article'], 'quantity' => null === $row ? '' : self::text($row['quantity']), 'revenue' => null === $row ? '' : (string) $row['revenue']];
        }
        $sections = [];
        foreach ($budget->getTracking() as $row) {
            $sections[$row['article']] = $row['section'];
        }

        return [
            'terms' => $fields,
            'opening' => array_map(static fn (int $cents): string => (string) $cents, $finance['opening']),
            'lines' => $lines,
            'costs' => $costs,
            'taxRate' => self::text($finance['taxRate']),
            'months' => 0 === $variances['months'] ? '' : (string) $variances['months'],
            'actuals' => $actuals,
            'article' => $variances['article'],
            'production' => self::text($variances['production']),
            'sections' => $sections,
        ];
    }

    private static function step(string $step): string
    {
        return \in_array($step, ['sales', 'supply', 'cash', 'statements', 'variances', 'actual'], true) ? $step : 'forecast';
    }

    private static function text(string $decimal): string
    {
        return str_replace('.', ',', $decimal);
    }

    /** @return \Closure(string, Money): ?Money what a cell shows: the tool's figure, or what the student typed */
    private static function shown(bool $fill, Budget $budget): \Closure
    {
        $answers = $budget->getAnswers();

        return static fn (string $cell, Money $computed): ?Money => $fill ? (isset($answers[$cell]) ? Money::cents($answers[$cell]) : null) : $computed;
    }

    /** At « Aucun filet », a student fills the tables; a teacher always reads them calculated. */
    private function fills(Dossier $dossier, AssistanceLevels $levels): bool
    {
        return !Assistance::at($levels->for($dossier))->calculatesCostTables($this->isGranted('ROLE_TEACHER'));
    }

    private function read(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_READ, $dossier)) {
            throw new NotFoundHttpException();
        }
    }

    private function enter(Dossier $dossier, Request $request, string $token): void
    {
        $this->read($dossier);
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier)) {
            throw new NotFoundHttpException();
        }
        if ($request->isMethod('POST') && !$this->isCsrfTokenValid($token, $request->request->getString('_token'))) {
            throw new NotFoundHttpException();
        }
    }

    private function budget(BudgetRepository $budgets, int $id): Budget
    {
        return $budgets->find($id) ?? throw new NotFoundHttpException();
    }
}
