<?php

declare(strict_types=1);

namespace App\Controller\Dossier;

use App\Entity\Dossier\Dossier;
use App\Enum\Audit\AuditAction;
use App\Enum\Audit\AuditActorRole;
use App\Repository\Audit\AuditEventRepository;
use App\Service\Accounting\Control\CoherenceReader;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Audit\DossierTrailCriteria;
use App\Service\Audit\DossierTrailExport;
use App\Service\Dossier\Flow\InformationFlows;
use App\Service\Mission\MissionModuleAccess;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Export\ExportFormat;
use App\Service\Shared\Export\TableExport;
use App\Service\Shared\ListPage;
use App\Service\Shared\QueryValue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Système d'information, the P7 views of lot 5 (step 5.7): « Contrôles » (the coherence controls of
 * the dossier, run at each display; at level G each one explains what it looks for), « Journal des
 * accès » (who opened the dossier, when in real time and at the dossier's date: the openings the
 * trail keeps apart) and « Flux d'information » (where the entries come from and what reads them).
 * Readings, for whoever opens the dossier (DossierRouteListener has asked DossierVoter::VIEW), as the
 * trail.
 */
#[Route('/d/{dossier}', requirements: ['dossier' => '\d+'])]
final class InformationSystemController extends AbstractController
{
    #[Route('/controls', name: 'app_dossier_controls', methods: ['GET'])]
    public function controls(Dossier $dossier, CoherenceReader $reader, AssistanceLevels $levels): Response
    {
        return $this->render('information_system/controls.html.twig', [
            'dossier' => $dossier,
            'report' => $reader->read($dossier),
            'explained' => $this->isGranted('ROLE_TEACHER') || Assistance::at($levels->for($dossier))->explainsAnomalies(),
        ]);
    }

    #[Route('/accesses', name: 'app_dossier_accesses', methods: ['GET'])]
    public function accesses(Dossier $dossier, Request $request, AuditEventRepository $events): Response
    {
        $id = (int) $dossier->getId();
        $criteria = self::criteria($request);
        $total = $events->countDossier($id, $criteria);
        $page = ListPage::fromRequest($request, 'dossier.accesses')->within($total);

        return $this->render('information_system/accesses.html.twig', [
            'dossier' => $dossier,
            'role' => null === $criteria->role ? '' : $criteria->role->value,
            'events' => $events->findDossierPage($id, $criteria, $page->offset(), $page->perPage),
            'total' => $total,
            'role_counts' => [
                'all' => $events->countDossier($id, $criteria->withRole(null)),
                'teacher' => $events->countDossier($id, $criteria->withRole(AuditActorRole::Teacher)),
                'student' => $events->countDossier($id, $criteria->withRole(AuditActorRole::Student)),
            ],
            'list_page' => $page,
        ]);
    }

    #[Route('/accesses/export.{format}', name: 'app_dossier_accesses_export', requirements: ['format' => 'csv|xlsx'], methods: ['GET'])]
    public function accessesExport(Dossier $dossier, Request $request, string $format, AuditEventRepository $events): Response
    {
        $table = DossierTrailExport::table($events->findDossierAll((int) $dossier->getId(), self::criteria($request)));

        return TableExport::response($table, ExportFormat::from($format), 'journal-des-acces-'.$dossier->getName());
    }

    #[Route('/flows', name: 'app_dossier_flows', methods: ['GET'])]
    public function flows(Dossier $dossier, InformationFlows $flows, MissionModuleAccess $modules): Response
    {
        // A screen the mission or the person's profile closes is drawn without a link (review 9D.R1): it answers a 404.
        $outputs = array_map(function (array $output) use ($dossier, $modules): array {
            $path = $this->generateUrl($output[2], ['dossier' => $dossier->getId()]);
            $open = $modules->allowsPath($dossier, $path) && (!isset($output[3]) || $this->isGranted($output[3], $dossier));

            return ['label' => $output[0], 'detail' => $output[1], 'path' => $open ? $path : null];
        }, InformationFlows::OUTPUTS);

        return $this->render('information_system/flows.html.twig', [
            'dossier' => $dossier,
            'flows' => $flows->read($dossier),
            'outputs' => $outputs,
        ]);
    }

    private static function criteria(Request $request): DossierTrailCriteria
    {
        return new DossierTrailCriteria(AuditActorRole::tryFrom(QueryValue::trimmed($request, 'role')), AuditAction::DossierOpened);
    }
}
