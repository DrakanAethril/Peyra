<?php

declare(strict_types=1);

namespace App\Controller\Finance;

use App\Entity\Dossier\Dossier;
use App\Entity\Finance\InvestmentStudy;
use App\Entity\Identity\User;
use App\Repository\Finance\InvestmentStudyRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Finance\Investment\InvestmentReports;
use App\Service\Finance\Investment\InvestmentStudies;
use App\Service\Finance\Investment\InvestmentStudyReader;
use App\Service\Finance\Investment\LoanMode;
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
 * Pilotage › Investissement (lot 5, step 5.5; gabarit G, « Enregistrer » F10): the dossier's
 * investment studies, then a study in three steps - « Projet » (cost, life, resale value, working
 * capital, rates, revenue and charges year by year: the net cash flows, NPV, IRR, payback, index),
 * « Financement » (a loan and a lease: the loan's table, the comparison of the ways of financing)
 * and « Plan de financement ». The tables are worked out at each display (InvestmentStudyReader),
 * each with its calculation, each exported; at « Aucun filet » a student fills them and the teacher
 * reads the tool's figures beside theirs. Read with ANALYTICS_READ, changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/investments', requirements: ['dossier' => '\d+'])]
final class InvestmentController extends AbstractController
{
    private const array STEPS = ['project', 'financing', 'plan'];

    #[Route('', name: 'app_investments', methods: ['GET', 'POST'])]
    public function index(Dossier $dossier, Request $request, InvestmentStudyRepository $studies, InvestmentStudies $door, #[CurrentUser] User $me): Response
    {
        $this->read($dossier);
        $errors = [];
        $label = '';
        if ($request->isMethod('POST')) {
            $this->enter($dossier, $request, 'investment-new-'.$dossier->getId());
            $label = PostValue::trimmed($request, 'label');
            $created = $door->create($dossier, $label, $me);
            if (null !== $created['study']) {
                $this->addFlash('status', 'Étude créée : saisissez le projet.');

                return $this->redirectToRoute('app_investments_project', ['dossier' => $dossier->getId(), 'study' => $created['study']->getId()]);
            }
            $errors = $created['errors'];
        }

        $list = $studies->findBy(['dossier' => $dossier], ['label' => 'ASC']);
        $amounts = [];
        foreach ($list as $study) {
            $project = $study->getProject();
            if (null !== $project) {
                $amounts[$study->getId()] = Money::cents($project['amount']);
            }
        }

        return $this->render('investments/index.html.twig', [
            'dossier' => $dossier,
            'studies' => $list,
            'amounts' => $amounts,
            'label' => $label,
            'errors' => $errors,
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/{study}', name: 'app_investments_project', requirements: ['study' => '\d+'], methods: ['GET'])]
    public function project(Dossier $dossier, int $study, InvestmentStudyRepository $studies, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('project', $dossier, $this->study($studies, $study), $levels, null, []);
    }

    #[Route('/{study}/financing', name: 'app_investments_financing', requirements: ['study' => '\d+'], methods: ['GET'])]
    public function financing(Dossier $dossier, int $study, InvestmentStudyRepository $studies, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('financing', $dossier, $this->study($studies, $study), $levels, null, []);
    }

    #[Route('/{study}/plan', name: 'app_investments_plan', requirements: ['study' => '\d+'], methods: ['GET'])]
    public function plan(Dossier $dossier, int $study, InvestmentStudyRepository $studies, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('plan', $dossier, $this->study($studies, $study), $levels, null, []);
    }

    #[Route('/{study}', name: 'app_investments_save', requirements: ['study' => '\d+'], methods: ['POST'])]
    public function save(Dossier $dossier, int $study, Request $request, InvestmentStudyRepository $studies, AssistanceLevels $levels, InvestmentStudies $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->study($studies, $study);
        $this->enter($dossier, $request, 'investment-'.$study);
        $step = self::step(PostValue::trimmed($request, 'step'));
        $comment = PostValue::trimmed($request, 'comment');
        if ('project' === $step) {
            $fields = ['comment' => $comment];
            foreach (['label', 'amount', 'years', 'residual', 'workingCapital', 'discountRate', 'taxRate'] as $field) {
                $fields[$field] = PostValue::trimmed($request, $field);
            }
            $form = ['fields' => $fields, 'revenues' => PostValue::stringsByKey($request, 'revenues'), 'charges' => PostValue::stringsByKey($request, 'charges'), 'comment' => $comment];
            $errors = $door->saveProject($entity, $fields, $form['revenues'], $form['charges'], $me);
        } else {
            $fields = [];
            foreach (['loanCapital', 'loanRate', 'loanYears', 'loanMode', 'rent', 'leaseYears', 'option', 'contribution', 'openingCash'] as $field) {
                $fields[$field] = PostValue::trimmed($request, $field);
            }
            $form = ['financing' => $fields, 'comment' => $comment];
            $errors = $door->saveFinancing($entity, $fields, $comment, $me);
        }
        if ([] !== $errors) {
            return $this->page($step, $dossier, $entity, $levels, $form, $errors);
        }
        $this->addFlash('status', 'Hypothèses enregistrées : les tableaux sont recalculés.');

        return $this->redirectToRoute('app_investments_'.$step, ['dossier' => $dossier->getId(), 'study' => $study]);
    }

    #[Route('/{study}/answers', name: 'app_investments_answers', requirements: ['study' => '\d+'], methods: ['POST'])]
    public function answers(Dossier $dossier, int $study, Request $request, InvestmentStudyRepository $studies, InvestmentStudies $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->study($studies, $study);
        $this->enter($dossier, $request, 'investment-'.$study);
        $typed = [];
        foreach (PostValue::stringsByKey($request, 'answers') as $cell => $cents) {
            $typed[$cell] = 1 === preg_match('/^-?\d{1,15}$/', $cents) ? (int) $cents : null;
        }
        $door->saveAnswers($entity, [...$entity->getAnswers(), ...$typed], array_keys(InvestmentStudyReader::calculate($entity)->cells()), $me);
        $this->addFlash('status', 'Tableaux enregistrés.');

        return $this->redirectToRoute('app_investments_'.self::step(PostValue::trimmed($request, 'step')), ['dossier' => $dossier->getId(), 'study' => $study]);
    }

    #[Route('/{study}/delete', name: 'app_investments_delete', requirements: ['study' => '\d+'], methods: ['POST'])]
    public function delete(Dossier $dossier, int $study, Request $request, InvestmentStudyRepository $studies, InvestmentStudies $door, #[CurrentUser] User $me): Response
    {
        $entity = $this->study($studies, $study);
        $this->enter($dossier, $request, 'investment-'.$study);
        $door->delete($entity, $me);
        $this->addFlash('status', 'Étude supprimée.');

        return $this->redirectToRoute('app_investments', ['dossier' => $dossier->getId()]);
    }

    #[Route('/{study}/{table}.{format}', name: 'app_investments_export', requirements: ['study' => '\d+', 'table' => 'flows|loan|comparison|plan', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, int $study, string $table, string $format, InvestmentStudyRepository $studies, AssistanceLevels $levels): Response
    {
        $this->read($dossier);
        $entity = $this->study($studies, $study);
        // At « Aucun filet » a student finds the figures: the export would write what the screen keeps back (review 5.8).
        if ($this->fills($dossier, $levels)) {
            throw new NotFoundHttpException();
        }
        $export = InvestmentReports::table($table, InvestmentStudyReader::calculate($entity), self::shown(false, $entity)) ?? throw new NotFoundHttpException();

        return TableExport::response($export, ExportFormat::from($format), $export->name.' '.$entity->getLabel());
    }

    /**
     * @param array<string, mixed>|null $form   what was posted, drawn again with its errors
     * @param array<string, string>     $errors
     */
    private function page(string $step, Dossier $dossier, InvestmentStudy $study, AssistanceLevels $levels, ?array $form, array $errors): Response
    {
        $fill = $this->fills($dossier, $levels);
        $project = $study->getProject();
        $financing = $study->getFinancing();
        $text = static fn (string $decimal): string => str_replace('.', ',', $decimal);
        $saved = [
            'fields' => [
                'label' => $study->getLabel(),
                'amount' => null === $project ? '' : (string) $project['amount'],
                'years' => null === $project ? '' : (string) $project['years'],
                'residual' => null === $project ? '' : (string) $project['residual'],
                'workingCapital' => null === $project ? '' : (string) $project['workingCapital'],
                'discountRate' => null === $project ? '' : $text($project['discountRate']),
                'taxRate' => null === $project ? '' : $text($project['taxRate']),
            ],
            'revenues' => array_map(strval(...), $project['revenues'] ?? []),
            'charges' => array_map(strval(...), $project['charges'] ?? []),
            'financing' => [
                'loanCapital' => 0 === $financing['loanCapital'] ? '' : (string) $financing['loanCapital'],
                'loanRate' => $text($financing['loanRate']),
                'loanYears' => 0 === $financing['loanYears'] ? '' : (string) $financing['loanYears'],
                'loanMode' => $financing['loanMode'],
                'rent' => 0 === $financing['rent'] ? '' : (string) $financing['rent'],
                'leaseYears' => 0 === $financing['leaseYears'] ? '' : (string) $financing['leaseYears'],
                'option' => 0 === $financing['option'] ? '' : (string) $financing['option'],
                'contribution' => 0 === $financing['contribution'] ? '' : (string) $financing['contribution'],
                'openingCash' => 0 === $financing['openingCash'] ? '' : (string) $financing['openingCash'],
            ],
            'comment' => $study->getComment(),
        ];

        return $this->render('investments/'.$step.'.html.twig', [
            'dossier' => $dossier,
            'study' => $study,
            'form' => [...$saved, ...$form ?? []],
            'errors' => $errors,
            'calculation' => InvestmentStudyReader::calculate($study),
            'max_years' => InvestmentStudies::MAX_YEARS,
            'loan_modes' => LoanMode::cases(),
            'fill' => $fill,
            'compare' => !$fill && [] !== $study->getAnswers(),
            'answers' => array_map(static fn (int $cents): Money => Money::cents($cents), $study->getAnswers()),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private static function step(string $step): string
    {
        return \in_array($step, self::STEPS, true) ? $step : 'project';
    }

    /** @return \Closure(string, Money): ?Money what a cell shows: the tool's figure, or what the student typed */
    private static function shown(bool $fill, InvestmentStudy $study): \Closure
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
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier) || !$this->isCsrfTokenValid($token, $request->request->getString('_token'))) {
            throw new NotFoundHttpException();
        }
    }

    private function study(InvestmentStudyRepository $studies, int $id): InvestmentStudy
    {
        return $studies->find($id) ?? throw new NotFoundHttpException();
    }
}
