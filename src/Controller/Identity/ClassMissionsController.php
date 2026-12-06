<?php

declare(strict_types=1);

namespace App\Controller\Identity;

use App\Entity\Identity\SchoolClass;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Security\Voter\DistributionVoter;
use App\Security\Voter\SchoolClassVoter;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Classe › Missions (design-ux.md § 3.3, gabarit L; step 2.10): the missions given to the
 * distributions of the class - mission, distribution, given, due, handed in -, each leading to its
 * follow-up for the distribution's author (DistributionVoter); the others' read as a line.
 */
final class ClassMissionsController extends AbstractController
{
    #[Route('/teacher/classes/{id}/missions', name: 'app_teacher_class_missions', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(#[MapEntity] SchoolClass $class, MissionAssignmentRepository $assignments, DistributionCopyRepository $copies, MissionProgressRepository $progresses, ExamSessionRepository $exams, ClockInterface $clock): Response
    {
        $this->denyAccessUnlessGranted(SchoolClassVoter::VIEW, $class);
        // A mission given to an exam is read in Classe › Épreuves (lot 6, step 6.1a).
        $examAssignments = $exams->assignmentIdsOf($class);
        $given = array_values(array_filter($assignments->findByClass($class), static fn (MissionAssignment $one): bool => !\in_array((int) $one->getId(), $examAssignments, true)));
        $submitted = [];
        foreach ($progresses->findByAssignments($given) as $progress) {
            if ($progress->isSubmitted()) {
                $submitted[(int) $progress->getAssignment()->getId()] = ($submitted[(int) $progress->getAssignment()->getId()] ?? 0) + 1;
            }
        }

        return $this->render('classes/missions.html.twig', [
            'class' => $class,
            'mission_rows' => array_map(fn (MissionAssignment $one): array => [
                'assignment' => $one,
                'dossiers' => \count(array_filter($copies->findByDistribution($one->getDistribution()), static fn ($copy): bool => null !== $copy->getDossier())),
                'submitted' => $submitted[(int) $one->getId()] ?? 0,
                'follow' => $this->isGranted(DistributionVoter::MANAGE, $one->getDistribution()),
            ], $given),
            'history' => !$this->isGranted(SchoolClassVoter::PLACE, $class),
            'now' => $clock->now(),
        ]);
    }
}
