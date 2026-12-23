<?php

declare(strict_types=1);

namespace App\Controller\Dossier;

use App\Entity\Dossier\Dossier;
use App\Repository\Mission\MissionPreparationRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The waiting page of a dossier being prepared for its mission (step 12.4): every page of the dossier comes here
 * meanwhile (MissionPreparationListener), and it leaves for the dashboard once the preparation ends, ready or not - it
 * asks `…/state` every two seconds. It names the mission, never what is played.
 */
#[Route('/d/{dossier}/preparing', requirements: ['dossier' => '\d+'])]
final class PreparingController extends AbstractController
{
    #[Route('', name: 'app_dossier_preparing', methods: ['GET'])]
    public function waiting(Dossier $dossier, MissionPreparationRepository $preparations): Response
    {
        $pending = $preparations->findPendingFor($dossier);

        return null === $pending
            ? $this->redirectToRoute('app_dossier_dashboard', ['dossier' => $dossier->getId()])
            : $this->render('dossier/preparing.html.twig', ['dossier' => $dossier, 'mission' => $pending->getAssignment()->getMission()]);
    }

    #[Route('/state', name: 'app_dossier_preparing_state', methods: ['GET'])]
    public function state(Dossier $dossier, MissionPreparationRepository $preparations): JsonResponse
    {
        return new JsonResponse(['running' => null !== $preparations->findPendingFor($dossier)]);
    }
}
