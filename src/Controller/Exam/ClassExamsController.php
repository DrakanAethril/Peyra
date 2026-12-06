<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Identity\SchoolClass;
use App\Security\Voter\ExamSessionVoter;
use App\Security\Voter\SchoolClassVoter;
use App\Service\Exam\ExamSessionRows;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Classe › Épreuves (lot 6, step 6.1a; design-ux.md §§ 2.6 and 3.3, gabarit L): the class's exam
 * sessions - title, kind, subject, scheduled moment, candidates, state read from their facts -, each
 * leading to its sheet for its author (ExamSessionVoter), and « Nouvelle épreuve » for a class of the
 * current year.
 */
final class ClassExamsController extends AbstractController
{
    #[Route('/teacher/classes/{id}/exams', name: 'app_teacher_class_exams', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(#[MapEntity] SchoolClass $class, ExamSessionRows $rows): Response
    {
        $this->denyAccessUnlessGranted(SchoolClassVoter::VIEW, $class);

        return $this->render('exam/class_exams.html.twig', [
            'class' => $class,
            'exam_rows' => array_map(fn (array $row): array => $row + ['manage' => $this->isGranted(ExamSessionVoter::MANAGE, $row['session'])], $rows->ofClass($class)),
            'history' => !$this->isGranted(SchoolClassVoter::PLACE, $class),
        ]);
    }
}
