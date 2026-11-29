<?php

declare(strict_types=1);

namespace App\Controller\Mission;

use App\Entity\Dossier\Dossier;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Mission\Correction\StudentCorrection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Ma correction » (step 2.11b; design-ux.md § 4.10 point 8): once the teacher published the
 * correction of a mission, whoever may open the dossier reads its gaps in words, the positioning and
 * the comment decided - never the answer key (StudentCorrection). Before the publication, or for a
 * dossier the mission was not given to: a 404.
 */
final class MissionCorrectionReceivedController extends AbstractController
{
    #[Route('/d/{dossier}/mission/{assignment}/correction', name: 'app_mission_correction_received', requirements: ['dossier' => '\d+', 'assignment' => '\d+'], methods: ['GET'])]
    public function show(Dossier $dossier, int $assignment, MissionAssignmentRepository $assignments, StudentCorrection $correction): Response
    {
        $given = $assignments->find($assignment);
        if (null === $given || !$correction->isPublishedFor($given, $dossier)) {
            throw new NotFoundHttpException('No correction published for this dossier.');
        }

        return $this->render('mission/correction/received.html.twig', [
            'dossier' => $dossier,
            'assignment' => $given,
            'received' => $correction->assessment($given, $dossier),
            'gaps' => $correction->gaps($given, $dossier),
        ]);
    }
}
