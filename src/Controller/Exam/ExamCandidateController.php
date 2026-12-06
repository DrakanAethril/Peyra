<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamLock;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSettlements;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A candidate's exam screens, through their dossier (lot 6, step 6.1b; design-ux.md § 4.11): the waiting
 * page before their start - the exam, their time, the documents allowed, neither the statement nor the
 * dossier -, the state the pages read again (time left on the server's clock, and their presence noted),
 * and « Rendre mon travail ».
 * ExamGate lets these three through whatever the time; every other route of the dossier answers by it.
 */
#[Route('/d/{dossier}/exam', requirements: ['dossier' => '\d+'])]
final class ExamCandidateController extends AbstractController
{
    #[Route('', name: 'app_exam_waiting', methods: ['GET'])]
    public function waiting(Dossier $dossier, ExamLocks $exams, ClockInterface $clock): Response
    {
        $lock = $this->lock($dossier, $exams, $clock);
        if (!$lock->isCandidate($this->getUser()) || !$lock->time->isWaiting()) {
            return $this->redirectToRoute('app_dossier_dashboard', ['dossier' => $dossier->getId(), 'subject' => $lock->time->isUnderWay() ? 1 : null]);
        }

        return $this->render('exam/waiting.html.twig', ['dossier' => $dossier, 'exam' => $lock]);
    }

    /**
     * The candidate's time, for the pages that count it down (and what the deadline decided, written once).
     * Asked by the candidate's own page, it notes their presence (step 6.1d) - never somebody else's asking,
     * nor somebody inside their account.
     */
    #[Route('/state', name: 'app_exam_state', methods: ['GET'])]
    public function state(Dossier $dossier, ExamLocks $exams, ExamSettlements $settlements, ExamCandidates $candidates, ClockInterface $clock): JsonResponse
    {
        $now = $clock->now();
        $lock = $this->lock($dossier, $exams, $clock);
        if (!$this->isGranted('IS_IMPERSONATOR') && $lock->isCandidate($this->getUser())) {
            $candidates->notePresence($lock->candidate, $now);
        }
        if ($lock->time->isFinished() && null === $lock->candidate->getSettledAt()) {
            $settlements->settle($lock->session(), $now);
        }
        $time = $lock->time;

        return new JsonResponse([
            'state' => $time->state->value,
            'deadline' => $time->deadline,
            'serverNow' => $now->getTimestamp(),
            'suspended' => $time->isSuspended(),
            'grantedMinutes' => $time->grantedMinutes,
            'remaining' => $time->remainingSeconds(),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/submit', name: 'app_exam_submit', methods: ['POST'])]
    public function submit(Dossier $dossier, Request $request, ExamLocks $exams, ExamCandidates $candidates, ClockInterface $clock): Response
    {
        $lock = $this->lock($dossier, $exams, $clock);
        $me = $this->getUser();
        if (!$lock->isCandidate($me) || !$me instanceof User) {
            throw new NotFoundHttpException('Only the candidate hands in their work.');
        }
        if (!$this->isCsrfTokenValid('exam-submit-'.$dossier->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
        try {
            $candidates->submit($lock->candidate, $me, $clock->now());
            $this->addFlash('status', 'Travail rendu : votre dossier est figé.');
        } catch (ExamRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('app_dossier_dashboard', ['dossier' => $dossier->getId()], Response::HTTP_SEE_OTHER);
    }

    private function lock(Dossier $dossier, ExamLocks $exams, ClockInterface $clock): ExamLock
    {
        return $exams->of($dossier, $clock->now()) ?? throw new NotFoundHttpException('Not an exam dossier.');
    }
}
