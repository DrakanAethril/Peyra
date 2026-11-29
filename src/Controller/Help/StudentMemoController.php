<?php

declare(strict_types=1);

namespace App\Controller\Help;

use App\Service\Help\StudentMemo;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Aide-mémoire de l'étudiant (lot 7, step 7.3): one printable page - the keyboard shortcuts, the
 * states of an entry, a restore point, handing a mission in. A student reads it under /dossiers, a
 * teacher under /teacher (so access_control answers 404 to the other role, never 403).
 */
final class StudentMemoController extends AbstractController
{
    #[Route('/dossiers/aide-memoire', name: 'app_student_memo', methods: ['GET'])]
    public function student(StudentMemo $memo): Response
    {
        return $this->page($memo, 'student/_layout.html.twig');
    }

    #[Route('/teacher/aide-memoire', name: 'app_teacher_memo', methods: ['GET'])]
    public function teacher(StudentMemo $memo): Response
    {
        return $this->page($memo, 'teacher/_layout.html.twig');
    }

    private function page(StudentMemo $memo, string $layout): Response
    {
        return $this->render('help/student_memo.html.twig', [
            'layout' => $layout,
            'shortcuts' => $memo->shortcuts(),
            'grid_shortcuts' => $memo->gridShortcuts(),
            'states' => $memo->entryStates(),
        ]);
    }
}
