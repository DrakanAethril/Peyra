<?php

declare(strict_types=1);

namespace App\Controller\Finance;

use App\Entity\Dossier\Dossier;
use App\Security\Voter\DossierRightVoter;
use App\Service\Finance\Dashboard\DashboardExports;
use App\Service\Finance\Dashboard\DashboardReader;
use App\Service\Finance\Dashboard\DashboardSpan;
use App\Service\Shared\Export\ExportFormat;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pilotage › Tableau de bord (lot 5, step 5.7; design-ux.md § 3.2 « Tableaux de bord », gabarit T):
 * the dossier's fixed indicators - chiffre d'affaires, marge, trésorerie, encours, délais de
 * règlement, masse salariale - over the month, the quarter or the exercise of the dossier's date,
 * against the one before, each leading to the state that explains it; two charts over the
 * exercise's months; both tables exported. A reading (ANALYTICS_READ), brouillard included. The
 * dashboards a student composes are postponed (README of the plan § 9 bis).
 */
#[Route('/d/{dossier}/indicators', requirements: ['dossier' => '\d+'])]
final class IndicatorsController extends AbstractController
{
    #[Route('', name: 'app_indicators', methods: ['GET'])]
    public function index(Dossier $dossier, Request $request, DashboardReader $reader): Response
    {
        $this->read($dossier);

        return $this->render('indicators/index.html.twig', [
            'dossier' => $dossier,
            'reading' => $reader->read($dossier, self::span($request)),
            'spans' => DashboardSpan::cases(),
        ]);
    }

    #[Route('/{table}.{format}', name: 'app_indicators_export', requirements: ['table' => 'indicators|months', 'format' => 'csv|xlsx'], methods: ['GET'])]
    public function export(Dossier $dossier, Request $request, string $table, string $format, DashboardReader $reader): Response
    {
        $this->read($dossier);
        $reading = $reader->read($dossier, self::span($request));
        if (!$reading->isAvailable()) {
            throw new NotFoundHttpException((string) $reading->unavailable);
        }
        $export = 'months' === $table ? DashboardExports::months($reading) : DashboardExports::indicators($reading);

        return TableExport::response($export, ExportFormat::from($format), $export->name.' '.$dossier->getName());
    }

    private static function span(Request $request): DashboardSpan
    {
        return DashboardSpan::tryFrom(QueryValue::trimmed($request, 'span')) ?? DashboardSpan::Month;
    }

    private function read(Dossier $dossier): void
    {
        if (!$this->isGranted(DossierRightVoter::ANALYTICS_READ, $dossier)) {
            throw new NotFoundHttpException();
        }
    }
}
