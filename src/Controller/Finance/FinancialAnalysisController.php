<?php

declare(strict_types=1);

namespace App\Controller\Finance;

use App\Entity\Dossier\Dossier;
use App\Entity\Finance\FinancialAnalysis;
use App\Entity\Identity\User;
use App\Enum\Finance\AnalysisCommentRubric;
use App\Repository\Finance\FinancialAnalysisRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Finance\Analysis\FinancialAnalyses;
use App\Service\Finance\Analysis\FinancialAnalysisReader;
use App\Service\Finance\Analysis\FinancialAnalysisReports;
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
 * Pilotage › Analyse financière (lot 5, steps 5.4a and 5.4b; gabarit R, design-ux.md § 3.2): views of the
 * exercise of the dossier's date, read on its financial statements (step 3.6) at each display -
 * « Soldes et CAF » (the management balances of the PCG and retreated, the CAF both ways, the sharing
 * of the value added), « Bilan fonctionnel » (masses, FRNG, BFR, net cash), « Ratios » (N and N-1),
 * « Financement et flux » (the PCG's funding table and the cash flows), « N / N-1 » (each table
 * against the previous exercise) and « Commentaire » (the student's text by rubric, read by the
 * teacher, kept with the dossier and so handed in with the mission). The retreatments are
 * the only thing kept (F10); every line shows its calculation, every table exports; at « Aucun
 * filet » a student fills the figures and the teacher reads them beside the tool's. Read with
 * ANALYTICS_READ, changed with ANALYTICS_ENTER.
 */
#[Route('/d/{dossier}/financial-analysis', requirements: ['dossier' => '\d+'])]
final class FinancialAnalysisController extends AbstractController
{
    /** The views, with the route each is read at. */
    private const array VIEWS = [
        'management' => 'app_financial_analysis',
        'functional' => 'app_financial_analysis_functional',
        'ratios' => 'app_financial_analysis_ratios',
        'funding' => 'app_financial_analysis_funding',
        'comparison' => 'app_financial_analysis_comparison',
        'comment' => 'app_financial_analysis_comment',
    ];

    #[Route('', name: 'app_financial_analysis', methods: ['GET'])]
    public function management(Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('management', $dossier, $reader, $analyses, $levels, null, []);
    }

    #[Route('/functional', name: 'app_financial_analysis_functional', methods: ['GET'])]
    public function functional(Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('functional', $dossier, $reader, $analyses, $levels, null, []);
    }

    #[Route('/ratios', name: 'app_financial_analysis_ratios', methods: ['GET'])]
    public function ratios(Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('ratios', $dossier, $reader, $analyses, $levels, null, []);
    }

    #[Route('/funding', name: 'app_financial_analysis_funding', methods: ['GET'])]
    public function funding(Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('funding', $dossier, $reader, $analyses, $levels, null, []);
    }

    #[Route('/comparison', name: 'app_financial_analysis_comparison', methods: ['GET'])]
    public function comparison(Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('comparison', $dossier, $reader, $analyses, $levels, null, []);
    }

    #[Route('/comment', name: 'app_financial_analysis_comment', methods: ['GET'])]
    public function comment(Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);

        return $this->page('comment', $dossier, $reader, $analyses, $levels, null, []);
    }

    #[Route('/comment', name: 'app_financial_analysis_comment_save', methods: ['POST'])]
    public function saveComment(Dossier $dossier, Request $request, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels, FinancialAnalyses $door, #[CurrentUser] User $me): Response
    {
        $this->enter($dossier, $request);
        $typed = [];
        foreach (AnalysisCommentRubric::cases() as $rubric) {
            $typed[$rubric->value] = $request->request->getString('comment_'.$rubric->value);
        }
        $errors = $door->saveComments($dossier, $typed, $me);
        if ([] !== $errors) {
            return $this->page('comment', $dossier, $reader, $analyses, $levels, $typed, $errors);
        }
        $this->addFlash('status', 'Commentaire enregistré.');

        return $this->redirectToRoute('app_financial_analysis_comment', ['dossier' => $dossier->getId()]);
    }

    #[Route('', name: 'app_financial_analysis_save', methods: ['POST'])]
    public function save(Dossier $dossier, Request $request, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels, FinancialAnalyses $door, #[CurrentUser] User $me): Response
    {
        $this->enter($dossier, $request);
        $view = self::view(PostValue::trimmed($request, 'view'));
        $typed = [];
        foreach (FinancialAnalysis::FIELDS as $field) {
            $typed[$field] = PostValue::trimmed($request, $field);
        }
        $errors = $door->saveRetreatments($dossier, $typed, $me);
        if ([] !== $errors) {
            return $this->page($view, $dossier, $reader, $analyses, $levels, $typed, $errors);
        }
        $this->addFlash('status', 'Retraitements enregistrés : les tableaux sont recalculés.');

        return $this->redirectToRoute(self::VIEWS[$view], ['dossier' => $dossier->getId()]);
    }

    #[Route('/answers', name: 'app_financial_analysis_answers', methods: ['POST'])]
    public function answers(Dossier $dossier, Request $request, FinancialAnalysisReader $reader, AssistanceLevels $levels, FinancialAnalyses $door, #[CurrentUser] User $me): Response
    {
        $this->enter($dossier, $request);
        $typed = [];
        foreach (PostValue::stringsByKey($request, 'answers') as $cell => $cents) {
            $typed[$cell] = 1 === preg_match('/^-?\d{1,15}$/', $cents) ? (int) $cents : null;
        }
        $door->saveAnswers($dossier, $typed, array_keys($reader->read($dossier, !$this->fills($dossier, $levels))->cells()), $me);
        $this->addFlash('status', 'Tableaux enregistrés.');

        return $this->redirectToRoute(self::VIEWS[self::view(PostValue::trimmed($request, 'view'))], ['dossier' => $dossier->getId()]);
    }

    #[Route('/{table}.{format}', name: 'app_financial_analysis_export', requirements: ['table' => 'sig|retreated|caf|value-added|functional|indicators|ratios|funding|flows|comparison', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, string $table, string $format, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels): Response
    {
        $this->read($dossier);
        // At « Aucun filet » a student finds the figures: the export would write what the screen keeps back (review 5.8).
        if ($this->fills($dossier, $levels)) {
            throw new NotFoundHttpException();
        }
        $reading = $reader->read($dossier, true);
        if (null === $reading->management || (\in_array($table, ['funding', 'flows'], true) && null === $reading->funding) || ('comparison' === $table && null === $reading->comparison)) {
            throw new NotFoundHttpException();
        }
        $export = FinancialAnalysisReports::table($table, $reading, self::shown(false, $analyses->findOf($dossier)?->getAnswers() ?? []));

        return TableExport::response($export, ExportFormat::from($format), $export->name.' '.$dossier->getCompany()->getName());
    }

    /**
     * @param array<string, string>|null $form   what was posted, drawn again with its errors
     * @param array<string, string>      $errors
     */
    private function page(string $view, Dossier $dossier, FinancialAnalysisReader $reader, FinancialAnalysisRepository $analyses, AssistanceLevels $levels, ?array $form, array $errors): Response
    {
        $fill = $this->fills($dossier, $levels);
        $reading = $reader->read($dossier, !$fill);
        $saved = $reading->saved;
        $answers = $analyses->findOf($dossier)?->getAnswers() ?? [];
        $fields = [];
        foreach (FinancialAnalysis::FIELDS as $field) {
            $fields[$field] = ('comment' === $view ? null : $form[$field] ?? null) ?? (isset($saved[$field]) && (0 !== $saved[$field] || \in_array($field, ['externalStaff', 'leasePayments'], true)) ? (string) $saved[$field] : '');
        }

        return $this->render('financial_analysis/'.$view.'.html.twig', [
            'dossier' => $dossier,
            'analysis_view' => $view,
            'reading' => $reading,
            'indicator_rows' => null === $reading->functional ? [] : FinancialAnalysisReports::indicatorRows($reading->functional),
            'fields' => $fields,
            'errors' => 'comment' === $view ? [] : $errors,
            'comment_errors' => 'comment' === $view ? $errors : [],
            'comment_texts' => 'comment' === $view && null !== $form ? $form : $reading->comments,
            'rubrics' => AnalysisCommentRubric::cases(),
            'view_routes' => self::VIEWS,
            'flow_sections' => null === $reading->funding ? [] : FinancialAnalysisReports::flowSections($reading->funding),
            'can_edit' => $this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier),
            'fill' => $fill,
            'compare' => !$fill && [] !== $answers,
            'answers' => array_map(static fn (int $cents): Money => Money::cents($cents), $answers),
        ], new Response(status: [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private static function view(string $view): string
    {
        return isset(self::VIEWS[$view]) ? $view : 'management';
    }

    /**
     * @param array<string, int> $answers
     *
     * @return \Closure(string, Money): ?Money what a cell shows: the tool's figure, or what the student typed
     */
    private static function shown(bool $fill, array $answers): \Closure
    {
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

    private function enter(Dossier $dossier, Request $request): void
    {
        $this->read($dossier);
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_ENTER, $dossier) || !$this->isCsrfTokenValid('financial-analysis-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException();
        }
    }
}
