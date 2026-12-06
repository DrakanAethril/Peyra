<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Enum\Exam\ExamEventKind;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamEventRepository;
use App\Security\Voter\ExamSessionVoter;
use App\Service\Exam\ExamHandIn;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSettlements;
use App\Service\Exam\ExamTimeText;
use App\Service\Shared\PostValue;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * After the exam (lot 6, step 6.1e; design-ux.md § 4.11, step 6, gabarit L), its author's alone (a 404 for
 * anybody else): each candidate's end - handed in at, or time over -, the time granted, the frozen dossier,
 * its productions, and the hand-in PDF made on request (never at the deadline): the cover, the productions
 * the exam expects, the saved SQL queries. A candidate who never started has no hand-in. From step 6.1f: « Corriger »
 * (the compared correction of the exam's mission) and « Lever le gel » - a working copy of the frozen dossier
 * made the candidate's own, with a reason; the original stays frozen.
 */
#[Route('/teacher/exams/{id}', requirements: ['id' => '\d+'])]
final class ExamAfterController extends AbstractController
{
    #[Route('/after', name: 'app_exam_after', methods: ['GET'])]
    public function after(#[MapEntity] ExamSession $session, ExamCandidateRepository $candidates, ExamEventRepository $events, DossierRepository $dossiers, ExamSettlements $settlements, ClockInterface $clock): Response
    {
        $this->guard($session);
        $now = $clock->now();
        $settlements->settle($session, $now);
        // The working copies already made, each candidate's: the journal's lines of a lifted freeze name them.
        $copies = [];
        foreach ($events->findBySessionAndKinds($session, [ExamEventKind::Unfrozen]) as $event) {
            $id = $event->getDetails()['dossier'] ?? null;
            $copy = \is_int($id) ? $dossiers->find($id) : null;
            if (null !== $copy && null !== $event->getCandidate()) {
                $copies[(int) $event->getCandidate()->getId()][] = $copy;
            }
        }
        $lines = [];
        foreach ($candidates->findBySession($session) as $candidate) {
            $time = ExamLocks::timeOf($candidate, $now);
            $lines[] = [
                'candidate' => $candidate,
                'time' => $time,
                'ended' => null === $time->endedAt ? null : (new \DateTimeImmutable('@'.$time->endedAt))->setTimezone($now->getTimezone()),
                'granted' => ExamTimeText::granted($session->getDurationMinutes(), $candidate->getExtraTimePercent(), $candidate->getExtensionMinutes()),
                'dossier' => $candidate->getDossier(),
                'copies' => $copies[(int) $candidate->getId()] ?? [],
            ];
        }

        return $this->render('exam/after.html.twig', ['session' => $session, 'class' => $session->getSchoolClass(), 'lines' => $lines]);
    }

    #[Route('/candidates/{candidate}/rendu.pdf', name: 'app_exam_handin', requirements: ['candidate' => '\d+'], methods: ['GET'])]
    public function handIn(#[MapEntity] ExamSession $session, #[MapEntity(id: 'candidate')] ExamCandidate $candidate, Request $request, ExamHandIn $handIn, ExamSettlements $settlements, ClockInterface $clock): Response
    {
        $this->guard($session);
        if ($candidate->getSession() !== $session) {
            throw new NotFoundHttpException('Not a candidate of this exam.');
        }
        $now = $clock->now();
        $settlements->settle($session, $now);
        if (!ExamLocks::timeOf($candidate, $now)->isFinished() || !$candidate->hasStarted()) {
            throw new NotFoundHttpException('Only a candidate whose time is over has a hand-in.');
        }

        return new Response($handIn->build($candidate, $request, $now), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, ExamHandIn::fileName($candidate)),
        ]);
    }

    #[Route('/candidates/{candidate}/unfreeze', name: 'app_exam_unfreeze', requirements: ['candidate' => '\d+'], methods: ['POST'])]
    public function unfreeze(#[MapEntity] ExamSession $session, #[MapEntity(id: 'candidate')] ExamCandidate $candidate, Request $request, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        if ($candidate->getSession() !== $session) {
            throw new NotFoundHttpException('Not a candidate of this exam.');
        }
        if (!$this->isCsrfTokenValid('exam-'.$session->getId(), $request->request->getString('_token'))) {
            throw new NotFoundHttpException('A stale form.');
        }
        try {
            $sessions->unfreeze($candidate, PostValue::trimmed($request, 'reason'), $me, $clock->now());
            $this->addFlash('status', \sprintf('Gel levé : une copie de travail du dossier de %s est faite, à son nom. Le dossier de l’épreuve reste figé.', $candidate->getStudent()->getDisplayName()));
        } catch (ExamRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('app_exam_after', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
    }

    private function guard(ExamSession $session): void
    {
        if (!$this->isGranted(ExamSessionVoter::MANAGE, $session)) {
            throw new NotFoundHttpException('Not an exam of yours.');
        }
    }
}
