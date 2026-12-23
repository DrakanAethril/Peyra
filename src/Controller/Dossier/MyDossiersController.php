<?php

declare(strict_types=1);

namespace App\Controller\Dossier;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Identity\EnrolmentRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Dossier\DossierListing;
use App\Service\Exam\ExamLocks;
use App\Service\Mission\Play\DossierMissionCards;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * « Mes dossiers », where a student lands (design-ux.md §§ 3.2 and 4.1): every dossier they hold -
 * their own and their groups' - grouped by school year, all years, a card each. Empty until a
 * teacher distributes one; the student's class of the year shown, or, without one, the amber
 * banner that says a teacher will place them. An exam dossier carries the badge « Épreuve » and where the
 * candidate's time stands, never its statement; a candidacy whose copy is not made yet is « en
 * préparation » (lot 6, step 6.1b). Any other dossier that plays a mission carries it: its rank and title,
 * the due date or the hand-in, the correction once published (DossierMissionCards) - or, while it is prepared for its
 * mission, that it is (step 12.4).
 */
final class MyDossiersController extends AbstractController
{
    #[Route('/dossiers', name: 'app_student_dossiers', methods: ['GET'])]
    public function index(SchoolYearRepository $years, EnrolmentRepository $enrolments, DossierRepository $dossiers, DossierListing $listing, ExamLocks $exams, ExamCandidateRepository $candidates, DossierMissionCards $missions, MissionPreparationRepository $preparations, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $year = $years->findCurrent();
        $held = $dossiers->findForStudent($me);
        $now = $clock->now();
        $examTimes = [];
        foreach ($exams->candidatesOf($held) as $dossierId => $candidate) {
            $examTimes[$dossierId] = ExamLocks::timeOf($candidate, $now);
        }
        $outsideExams = array_values(array_filter($held, static fn (Dossier $dossier): bool => !\array_key_exists((int) $dossier->getId(), $examTimes)));

        return $this->render('student/dossiers.html.twig', [
            'enrolment' => null === $year ? null : $enrolments->findOneForStudentAndYear($me, $year),
            'groups' => $listing->byYear($held),
            'exam_times' => $examTimes,
            'missions' => $missions->of($outsideExams, $now),
            'preparations' => $preparations->findUnreadyByDossier(array_map(static fn (Dossier $dossier): int => (int) $dossier->getId(), $outsideExams)),
            'pending_exams' => $candidates->findPendingForStudent($me),
        ]);
    }
}
