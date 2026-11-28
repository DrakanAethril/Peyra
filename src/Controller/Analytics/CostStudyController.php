<?php

declare(strict_types=1);

namespace App\Controller\Analytics;

use App\Entity\Analytics\CostStudy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Repository\Analytics\CostStudyRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Analytics\Costs\CostReports;
use App\Service\Analytics\Costs\CostStudies;
use App\Service\Analytics\Costs\FullCostReader;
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
 * Pilotage › Coûts complets (lot 5, step 5.2; gabarit E, « Calculer »): the dossier's cost studies,
 * then a study in two steps - « Répartition » (its period, the direct charges, each centre's role,
 * an auxiliary's key, a principal's unit of work: the table of distribution of the indirect
 * charges) and « Coûts des produits » (each product's hypotheses: its costs, its analytic result).
 * The tables are calculated at each display (FullCostReader, FullCosts), each with its formulas and
 * sources, each exported; at « Aucun filet » a student fills them and the teacher reads the tool's
 * figures beside theirs. Read with ANALYTICS_READ, changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/costs', requirements: ['dossier' => '\d+'])]
final class CostStudyController extends AbstractController
{
    #[Route('', name: 'app_costs', methods: ['GET'])]
    public function index(Dossier $dossier, CostStudyRepository $studies): Response
    {
        $this->read($dossier);

        return $this->render('costs/index.html.twig', [
            'dossier' => $dossier,
            'studies' => $studies->findBy(['dossier' => $dossier], ['periodEnd' => 'DESC', 'label' => 'ASC']),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ]);
    }

    #[Route('/new', name: 'app_costs_new', methods: ['GET', 'POST'])]
    public function new(Dossier $dossier, Request $request, AnalyticAxisRepository $axes, CostStudies $studies, #[CurrentUser] User $me): Response
    {
        $this->enter($dossier, $request, 'cost-study-new-'.$dossier->getId());
        $axisList = $axes->findBy(['dossier' => $dossier], ['code' => 'ASC']);
        $date = $dossier->getDossierDate();
        $values = ['label' => '', 'axis' => ($axisList[0] ?? null)?->getCode() ?? '', 'start' => $date->format('Y').'-01-01', 'end' => $date->format('Y-m-d')];
        $errors = [];
        if ($request->isMethod('POST')) {
            $values = ['label' => PostValue::trimmed($request, 'label'), 'axis' => PostValue::trimmed($request, 'axis'), 'start' => PostValue::trimmed($request, 'periodStart'), 'end' => PostValue::trimmed($request, 'periodEnd')];
            $axis = null;
            foreach ($axisList as $candidate) {
                $axis = $candidate->getCode() === $values['axis'] ? $candidate : $axis;
            }
            $created = $studies->create($dossier, $values['label'], $axis, $values['start'], $values['end'], $me);
            if (null !== $created['study']) {
                $this->addFlash('status', 'Étude créée : donnez à chaque centre son rôle, puis enregistrez.');

                return $this->redirectToRoute('app_costs_study', ['dossier' => $dossier->getId(), 'study' => $created['study']->getId()]);
            }
            $errors = $created['errors'];
        }

        return $this->render('costs/new.html.twig', [
            'dossier' => $dossier,
            'axis_list' => $axisList,
            'values' => $values,
            'errors' => $errors,
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{study}', name: 'app_costs_study', requirements: ['study' => '\d+'], methods: ['GET'])]
    public function distribution(Dossier $dossier, int $study, CostStudyRepository $studies, AnalyticSectionRepository $sections, FullCostReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('distribution', $dossier, $this->study($studies, $study), $sections, $reader, $levels, null, []);
    }

    #[Route('/{study}/products', name: 'app_costs_products', requirements: ['study' => '\d+'], methods: ['GET'])]
    public function products(Dossier $dossier, int $study, CostStudyRepository $studies, AnalyticSectionRepository $sections, FullCostReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('products', $dossier, $this->study($studies, $study), $sections, $reader, $levels, null, []);
    }

    #[Route('/{study}', name: 'app_costs_save', requirements: ['study' => '\d+'], methods: ['POST'])]
    public function save(Dossier $dossier, int $study, Request $request, CostStudyRepository $studies, AnalyticSectionRepository $sections, FullCostReader $reader, AssistanceLevels $levels, CostStudies $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->study($studies, $study);
        $this->enter($dossier, $request, 'cost-study-'.$study);
        $step = 'products' === PostValue::trimmed($request, 'step') ? 'products' : 'distribution';
        $form = self::stored($entity);
        foreach (['label', 'start', 'end', 'directAccounts', 'comment'] as $field) {
            if ($request->request->has($field)) {
                $form['fields'][$field] = PostValue::trimmed($request, $field);
            }
        }
        if ($request->request->has('labourRate')) {
            $form['fields']['labourRate'] = PostValue::cents($request, 'labourRate');
        }
        if ('distribution' === $step) {
            $form['centres'] = PostValue::rows($request, 'centres');
        } else {
            $form['products'] = PostValue::rows($request, 'products');
        }
        $errors = $door->save($entity, $form['fields'], $form['centres'], $form['products'], $me);
        if ([] !== $errors) {
            return $this->page($step, $dossier, $entity, $sections, $reader, $levels, $form, $errors);
        }
        $this->addFlash('status', 'Hypothèses enregistrées : les tableaux sont recalculés.');

        return $this->redirectToRoute('distribution' === $step ? 'app_costs_study' : 'app_costs_products', ['dossier' => $dossier->getId(), 'study' => $study]);
    }

    #[Route('/{study}/answers', name: 'app_costs_answers', requirements: ['study' => '\d+'], methods: ['POST'])]
    public function answers(Dossier $dossier, int $study, Request $request, CostStudyRepository $studies, FullCostReader $reader, CostStudies $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->study($studies, $study);
        $this->enter($dossier, $request, 'cost-study-'.$study);
        $result = $reader->calculate($entity)['result'] ?? throw new NotFoundHttpException();
        $typed = [];
        foreach (PostValue::stringsByKey($request, 'answers') as $cell => $cents) {
            $typed[$cell] = 1 === preg_match('/^-?\d{1,15}$/', $cents) ? (int) $cents : null;
        }
        $door->saveAnswers($entity, [...array_map(static fn (int $cents): ?int => $cents, $entity->getAnswers()), ...$typed], array_keys($result->cells()), $me);
        $this->addFlash('status', 'Tableaux enregistrés.');

        return $this->redirectToRoute('products' === PostValue::trimmed($request, 'step') ? 'app_costs_products' : 'app_costs_study', ['dossier' => $dossier->getId(), 'study' => $study]);
    }

    #[Route('/{study}/delete', name: 'app_costs_delete', requirements: ['study' => '\d+'], methods: ['POST'])]
    public function delete(Dossier $dossier, int $study, Request $request, CostStudyRepository $studies, CostStudies $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->study($studies, $study);
        $this->enter($dossier, $request, 'cost-study-'.$study);
        $door->delete($entity, $me);
        $this->addFlash('status', 'Étude supprimée.');

        return $this->redirectToRoute('app_costs', ['dossier' => $dossier->getId()]);
    }

    #[Route('/{study}/{table}.{format}', name: 'app_costs_export', requirements: ['study' => '\d+', 'table' => 'distribution|costs|results|absorption', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, int $study, string $table, string $format, CostStudyRepository $studies, FullCostReader $reader, AssistanceLevels $levels): Response
    {
        $this->read($dossier);
        $entity = $this->study($studies, $study);
        $result = $reader->calculate($entity)['result'] ?? throw new NotFoundHttpException();
        $fill = $this->fills($dossier, $levels);
        if ($fill && \in_array($table, ['results', 'absorption'], true)) {
            throw new NotFoundHttpException();
        }
        $export = CostReports::table($table, $result, self::shown($fill, $entity));

        return TableExport::response($export, ExportFormat::from($format), $export->name.' '.$entity->getLabel());
    }

    /**
     * @param array{fields: array{label: string, start: string, end: string, directAccounts: string, labourRate: ?int, comment: string}, centres: list<array<string, string>>, products: list<array<string, string>>}|null $form
     * @param array<string, string>                                                                                                                                                                                   $errors
     */
    private function page(string $step, Dossier $dossier, CostStudy $study, AnalyticSectionRepository $sections, FullCostReader $reader, AssistanceLevels $levels, ?array $form, array $errors): Response
    {
        $form ??= self::stored($study);
        $calculation = $reader->calculate($study);
        $fill = $this->fills($dossier, $levels);
        $byCode = [];
        foreach ($form['centres'] as $row) {
            $byCode[$row['section'] ?? ''] = $row;
        }
        $centreRows = [];
        foreach ($sections->findBy(['axis' => $study->getAxis()], ['code' => 'ASC']) as $section) {
            $row = $byCode[$section->getCode()] ?? [];
            $centreRows[] = ['section' => $section->getCode(), 'label' => $section->getLabel(), 'role' => $row['role'] ?? 'production', 'key' => $row['key'] ?? '', 'unit' => $row['unit'] ?? '', 'quantity' => str_replace('.', ',', $row['quantity'] ?? '')];
        }
        $productRows = $form['products'];
        for ($slot = 0; $slot < 2; ++$slot) {
            $productRows[] = ['article' => '', 'produced' => '', 'sold' => '', 'price' => '', 'hours' => '', 'materials' => '', 'units' => ''];
        }

        return $this->render('costs/'.$step.'.html.twig', [
            'dossier' => $dossier,
            'study' => $study,
            'form' => $form,
            'centre_rows' => $centreRows,
            'product_rows' => $productRows,
            'errors' => $errors,
            'result' => $calculation['result'],
            'refusal' => $calculation['refusal'],
            'fill' => $fill,
            'compare' => !$fill && [] !== $study->getAnswers(),
            'answers' => array_map(static fn (int $cents): Money => Money::cents($cents), $study->getAnswers()),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return array{fields: array{label: string, start: string, end: string, directAccounts: string, labourRate: ?int, comment: string}, centres: list<array<string, string>>, products: list<array<string, string>>} */
    private static function stored(CostStudy $study): array
    {
        return [
            'fields' => [
                'label' => $study->getLabel(),
                'start' => $study->getPeriodStart()->format('Y-m-d'),
                'end' => $study->getPeriodEnd()->format('Y-m-d'),
                'directAccounts' => $study->getDirectAccounts(),
                'labourRate' => $study->getLabourRate()->cents,
                'comment' => $study->getComment(),
            ],
            'centres' => $study->getCentres(),
            'products' => array_map(static fn (array $row): array => [
                'article' => $row['article'],
                'produced' => str_replace('.', ',', $row['produced']),
                'sold' => str_replace('.', ',', $row['sold']),
                'price' => (string) $row['price'],
                'hours' => str_replace('.', ',', $row['hours']),
                'materials' => $row['materials'],
                'units' => $row['units'],
            ], $study->getProducts()),
        ];
    }

    /** @return \Closure(string, Money): ?Money what a cell shows: the tool's figure, or what the student typed */
    private static function shown(bool $fill, CostStudy $study): \Closure
    {
        $answers = $study->getAnswers();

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

    private function study(CostStudyRepository $studies, int $id): CostStudy
    {
        return $studies->find($id) ?? throw new NotFoundHttpException();
    }

}
