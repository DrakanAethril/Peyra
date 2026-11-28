<?php

declare(strict_types=1);

namespace App\Controller\Analytics;

use App\Controller\Accounting\Edition\EditionControllerTrait;
use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Dossier\Dossier;
use App\Repository\Analytics\AnalyticAxisRepository;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Security\Voter\DossierRightVoter;
use App\Service\Accounting\Edition\Editions;
use App\Service\Accounting\Edition\EditionWindow;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Analytics\AnalyticReader;
use App\Service\Analytics\AnalyticReconciliation;
use App\Service\Analytics\AnalyticReports;
use App\Service\Shared\Export\ExportFormat;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pilotage › Analytique (lot 5, step 5.1; gabarit R): the analytic balance (charges and products of
 * each section of an axis, by account), the analytic ledger of a section, and the reconciliation
 * of an axis with the general accounting, each step of its calculation written beside its amount.
 * A window inside one exercise and the brouillard chips, as the general editions; each exports to
 * the spreadsheet. Read with ANALYTICS_READ.
 */
#[Route('/d/{dossier}/analytics', requirements: ['dossier' => '\d+'])]
final class AnalyticReportsController extends AbstractController
{
    use EditionControllerTrait;

    #[Route('', name: 'app_analytics_balance', methods: ['GET'])]
    public function balance(Dossier $dossier, Request $request, Editions $editions, AnalyticAxisRepository $axes, AnalyticReader $reader): Response
    {
        $reading = $this->reading($dossier, $request, $editions, $axes);
        $sections = null === $reading['axis'] || null === $reading['window']->exercise ? [] : $reader->balance($reading['axis'], $reading['window']->from, $reading['window']->to, $reading['scope']);

        return $this->render('analytics/balance.html.twig', [...$reading, 'sections' => $sections, 'total' => AnalyticReports::total($sections)]);
    }

    #[Route('/ledger', name: 'app_analytics_ledger', methods: ['GET'])]
    public function ledger(Dossier $dossier, Request $request, Editions $editions, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticReader $reader): Response
    {
        $reading = $this->reading($dossier, $request, $editions, $axes);
        $section = $this->section($reading['axis'], $request, $sections);

        return $this->render('analytics/ledger.html.twig', [
            ...$reading,
            'section' => $section,
            'section_list' => null === $reading['axis'] ? [] : $sections->findBy(['axis' => $reading['axis']], ['code' => 'ASC']),
            'rows' => null === $section || null === $reading['window']->exercise ? [] : $reader->ledger($section, $reading['window']->from, $reading['window']->to, $reading['scope']),
            'keep' => [...$reading['keep'], 'section' => $section?->getCode()],
        ]);
    }

    #[Route('/reconciliation', name: 'app_analytics_reconciliation', methods: ['GET'])]
    public function reconciliation(Dossier $dossier, Request $request, Editions $editions, AnalyticAxisRepository $axes, AnalyticReader $reader): Response
    {
        $reading = $this->reading($dossier, $request, $editions, $axes);
        $figures = null === $reading['axis'] || null === $reading['window']->exercise ? null : $reader->reconciliation($dossier, $reading['axis'], $reading['window']->from, $reading['window']->to, $reading['scope']);

        return $this->render('analytics/reconciliation.html.twig', [...$reading, 'table' => null === $figures ? null : AnalyticReconciliation::compute($figures)]);
    }

    #[Route('/{report}.{format}', name: 'app_analytics_export', requirements: ['report' => 'balance|ledger|reconciliation', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, Request $request, string $report, string $format, Editions $editions, AnalyticAxisRepository $axes, AnalyticSectionRepository $sections, AnalyticReader $reader): Response
    {
        $reading = $this->reading($dossier, $request, $editions, $axes);
        $axis = $reading['axis'] ?? throw new NotFoundHttpException();
        $window = $reading['window'];
        if (null === $window->exercise) {
            throw new NotFoundHttpException();
        }
        $table = match ($report) {
            'balance' => AnalyticReports::balanceTable($axis, $reader->balance($axis, $window->from, $window->to, $reading['scope'])),
            'ledger' => AnalyticReports::ledgerTable($section = $this->section($axis, $request, $sections) ?? throw new NotFoundHttpException(), $reader->ledger($section, $window->from, $window->to, $reading['scope'])),
            default => AnalyticReports::reconciliationTable($axis, AnalyticReconciliation::compute($reader->reconciliation($dossier, $axis, $window->from, $window->to, $reading['scope']))),
        };

        return TableExport::response($table, ExportFormat::from($format), $table->name.' '.$dossier->getName());
    }

    /** @return array{dossier: Dossier, window: EditionWindow, scope: EntryScope, axis: ?AnalyticAxis, axis_list: list<AnalyticAxis>, keep: array<string, string|null>, error: ?string} */
    private function reading(Dossier $dossier, Request $request, Editions $editions, AnalyticAxisRepository $axes): array
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_READ, $dossier)) {
            throw new NotFoundHttpException();
        }
        $window = $editions->window($dossier, QueryValue::trimmed($request, 'from'), QueryValue::trimmed($request, 'to'));
        $scope = self::scope($request);
        $list = $axes->findBy(['dossier' => $dossier], ['code' => 'ASC']);
        $code = mb_strtoupper(QueryValue::trimmed($request, 'axis'));
        // The axis named, else the first one (an unknown code reads the first).
        $axis = $list[0] ?? null;
        foreach ($list as $candidate) {
            if ($candidate->getCode() === $code) {
                $axis = $candidate;
            }
        }

        return [
            'dossier' => $dossier,
            'window' => $window,
            'scope' => $scope,
            'axis' => $axis,
            'axis_list' => $list,
            'keep' => self::keep($window, $scope, ['axis' => $axis?->getCode()]),
            'error' => $window->error,
        ];
    }

    private function section(?AnalyticAxis $axis, Request $request, AnalyticSectionRepository $sections): ?AnalyticSection
    {
        if (null === $axis) {
            return null;
        }
        $code = mb_strtoupper(QueryValue::trimmed($request, 'section'));

        return '' === $code ? ($sections->findBy(['axis' => $axis], ['code' => 'ASC'], 1)[0] ?? null) : $sections->findOneBy(['axis' => $axis, 'code' => $code]);
    }
}
