<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Dossier\Dossier;
use App\Security\Voter\ExamSessionVoter;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamProductions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Productions à imprimer » (lot 6, step 6.1e), in an exam dossier once its candidate's time is over: the
 * productions the exam expects, each a link to the PDF the dossier's own screen makes at its default
 * window, the saved SQL queries with the result they kept, and the downloads that already exist (the FEC,
 * the SQL tool's base). For the candidate and the exam's author; before the end, nothing is offered.
 */
#[Route('/d/{dossier}/exam/productions', requirements: ['dossier' => '\d+'])]
final class ExamProductionsController extends AbstractController
{
    #[Route('', name: 'app_exam_productions', methods: ['GET'])]
    public function index(Dossier $dossier, ExamLocks $exams, ExamProductions $productions, ClockInterface $clock): Response
    {
        $lock = $exams->of($dossier, $clock->now()) ?? throw new NotFoundHttpException('Not an exam dossier.');
        if (!$lock->isCandidate($this->getUser()) && !$this->isGranted(ExamSessionVoter::MANAGE, $lock->session())) {
            throw new NotFoundHttpException('Neither the candidate nor the author.');
        }
        $over = $lock->time->isFinished();

        return $this->render('exam/productions.html.twig', [
            'dossier' => $dossier,
            'exam' => $lock,
            'over' => $over,
            'groups' => $over ? $productions->of($lock->session(), $dossier) : [],
        ]);
    }
}
