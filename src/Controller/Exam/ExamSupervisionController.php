<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Security\Voter\ExamSessionVoter;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSettlements;
use App\Service\Exam\ExamSupervision;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\PostValue;
use App\Service\Shared\QueryValue;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * An exam's supervision (lot 6, step 6.1d; design-ux.md § 4.11, step 4, gabarit S), its author's alone
 * (ExamSessionVoter, a 404 for anybody else): one row per candidate - copy, presence, start, extra time,
 * extensions, planned end, time left, state -, never their work. Redrawn when the session's topic
 * announces a gesture or a sighting, and every 30 seconds. From here: « Démarrer l'épreuve » and
 * « Démarrer » (the sheet's routes, sent back here), « Suspendre » / « Reprendre » for a collective
 * incident, « Ajouter du temps » and « Rendre le temps perdu » for one candidate (a dialog, reason
 * required), « Clore l'épreuve » once nobody composes.
 */
#[Route('/teacher/exams/{id}', requirements: ['id' => '\d+'])]
final class ExamSupervisionController extends AbstractController
{
    #[Route('/live', name: 'app_exam_live', methods: ['GET'])]
    public function live(#[MapEntity] ExamSession $session, ExamSupervision $supervision, ExamSettlements $settlements, ClockInterface $clock): Response
    {
        $this->guard($session);
        $now = $clock->now();
        $settlements->settle($session, $now);

        return $this->render('exam/live.html.twig', ['view' => $supervision->read($session, $now), 'class' => $session->getSchoolClass(), 'now' => $now]);
    }

    #[Route('/suspend', name: 'app_exam_suspend', methods: ['POST'])]
    public function suspend(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        $now = $clock->now();
        try {
            $sessions->suspend($session, PostValue::trimmed($request, 'reason'), $me, $now);
            $this->addFlash('status', \sprintf('Épreuve suspendue à %s : le temps de chaque candidat est arrêté.', FrenchFormat::clock($now)));
        } catch (ExamRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->back($session);
    }

    #[Route('/resume', name: 'app_exam_resume', methods: ['POST'])]
    public function resume(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        $now = $clock->now();
        try {
            $sessions->resume($session, $me, $now);
            $this->addFlash('status', \sprintf('Épreuve reprise à %s : chaque échéance a reculé de la durée de la suspension.', FrenchFormat::clock($now)));
        } catch (ExamRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->back($session);
    }

    #[Route('/close', name: 'app_exam_close', methods: ['POST'])]
    public function close(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        try {
            $sessions->close($session, $me, $clock->now());
            $this->addFlash('status', 'Épreuve close. Les candidats jamais démarrés sont notés absents ; rien n’est supprimé.');
        } catch (ExamRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->back($session);
    }

    /**
     * The dialog « Ajouter du temps » (a fragment fetched at opening, posted back by fetch: a refusal is
     * the fragment again with a 422, a success a redirect to the supervision). `?lost=1` prefills it with
     * the minutes and the reason of the resumption that waits (« Rendre le temps perdu »).
     */
    #[Route('/candidates/{candidate}/extend', name: 'app_exam_extend', requirements: ['candidate' => '\d+'], methods: ['GET', 'POST'])]
    public function extend(#[MapEntity] ExamSession $session, #[MapEntity(id: 'candidate')] ExamCandidate $candidate, Request $request, ExamSessions $sessions, ExamSupervision $supervision, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        if ($candidate->getSession() !== $session) {
            throw new NotFoundHttpException('Not a candidate of this exam.');
        }
        $now = $clock->now();
        $minutes = '';
        $reason = '';
        $error = null;
        if ($request->isMethod('POST')) {
            $this->csrf($request, $session);
            $minutes = PostValue::trimmed($request, 'minutes');
            $reason = PostValue::trimmed($request, 'reason');
            try {
                if (1 !== preg_match('/^\d{1,3}$/', $minutes)) {
                    throw new ExamRefused(\sprintf('Ajoutez de 1 à %d minutes.', ExamSessions::MAX_EXTENSION));
                }
                $sessions->extend($candidate, (int) $minutes, $reason, $me, $now);
                $this->addFlash('status', \sprintf('%s accordées à %s.', FrenchFormat::duration((int) $minutes), $candidate->getStudent()->getDisplayName()));

                return $this->redirectToRoute('app_exam_live', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
            } catch (ExamRefused $refused) {
                $error = $refused->getMessage();
            }
        } elseif (QueryValue::bool($request, 'lost')) {
            foreach ($supervision->read($session, $now)->rows as $row) {
                if ($row->candidate === $candidate && null !== $row->lostMinutes) {
                    $minutes = (string) $row->lostMinutes;
                    $reason = (string) $row->lostReason;
                }
            }
        }

        return $this->render('exam/_extend.html.twig', [
            'session' => $session,
            'candidate' => $candidate,
            'time' => ExamLocks::timeOf($candidate, $now),
            'minutes' => $minutes,
            'reason' => $reason,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    private function back(ExamSession $session): Response
    {
        return $this->redirectToRoute('app_exam_live', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
    }

    private function guard(ExamSession $session): void
    {
        if (!$this->isGranted(ExamSessionVoter::MANAGE, $session)) {
            throw new NotFoundHttpException('Not an exam of yours.');
        }
    }

    private function csrf(Request $request, ExamSession $session): void
    {
        if (!$this->isCsrfTokenValid('exam-'.$session->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
    }
}
