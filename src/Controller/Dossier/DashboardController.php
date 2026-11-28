<?php

declare(strict_types=1);

namespace App\Controller\Dossier;

use App\Entity\Dossier\Dossier;
use App\Enum\Mission\MissionModule;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\ExerciseRepository;
use App\Service\Mission\MissionModuleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The dossier's dashboard (design-ux.md § 3.2, gabarit T), where the switcher and the rail's brand
 * lead: the company, its exercise and the dossier's date, and what waits - the pièces to process and
 * the brouillard of the exercise (review 2.12b: the card said « Rien à traiter » over four pièces),
 * each only when the mission opens its module. DossierRouteListener has opened the dossier.
 */
final class DashboardController extends AbstractController
{
    #[Route('/d/{dossier}', name: 'app_dossier_dashboard', requirements: ['dossier' => '\d+'], methods: ['GET'])]
    public function index(Dossier $dossier, ExerciseRepository $exercises, DocumentRepository $documents, EntryRepository $entries, MissionModuleAccess $modules): Response
    {
        $exercise = $exercises->findAt($dossier, $dossier->getDossierDate());

        return $this->render('dossier/dashboard.html.twig', [
            'dossier' => $dossier,
            'exercises' => $exercises->findByDossier($dossier),
            'to_process' => $modules->allows($dossier, MissionModule::Documents) ? $documents->countToProcess($dossier) : 0,
            'drafts' => null !== $exercise && $modules->allows($dossier, MissionModule::Accounting) ? $entries->countDraftsInExercise($exercise) : 0,
        ]);
    }
}
