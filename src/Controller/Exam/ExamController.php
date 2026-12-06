<?php

declare(strict_types=1);

namespace App\Controller\Exam;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\User;
use App\Enum\Accounting\AccountingBehaviour;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Exam\ExamKind;
use App\Enum\Exam\ExamProduction;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Security\Voter\ExamSessionVoter;
use App\Service\Dossier\Distribution\DistributionProgress;
use App\Service\Dossier\Distribution\DistributionQueue;
use App\Service\Dossier\Distribution\DistributionRefused;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamRefused;
use App\Service\Exam\ExamSessionRows;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSettings;
use App\Service\Exam\ExamSettlements;
use App\Service\Shared\DateValue;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\PostValue;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * An exam session's sheet (lot 6, step 6.1a), its author's alone (ExamSessionVoter, a 404 for anybody
 * else): how far the candidates' copies stand - redrawn live by the distribution's topic and asked again
 * while copies are pending, « Relancer » on a failed one -, the settings, changed until the first start
 * (F10), each candidate's extra time until their start, and « Supprimer l'épreuve » before any start (a
 * récapitulatif, then the title typed). From step 6.1b: each candidate's time granted and state, « Démarrer
 * l'épreuve » (every ready candidate at once, confirmation bar) and « Démarrer » on a candidate's line; the
 * ends the deadlines decided are written as the sheet is read (ExamSettlements).
 */
#[Route('/teacher/exams/{id}', requirements: ['id' => '\d+'])]
final class ExamController extends AbstractController
{
    #[Route('', name: 'app_exam', methods: ['GET'])]
    public function show(#[MapEntity] ExamSession $session, ExamCandidateRepository $candidates, DistributionCopyRepository $copies, DistributionQueue $queue, ExamSessionRows $rows, ExamSessions $sessions, ExamSettlements $settlements, ClockInterface $clock): Response
    {
        $this->guard($session);
        $settlements->settle($session, $clock->now());
        $distribution = $session->getDistribution();
        $progress = DistributionProgress::of($copies->countByState([$distribution])[(int) $distribution->getId()] ?? []);
        // Asked again every two seconds while copies are pending: a few more are made after each answer.
        if ($progress->pending > 0) {
            $queue->add($distribution);
        }

        $form = self::form($session->settings());

        return $this->render('exam/show.html.twig', $this->sheet($session, $candidates, $progress, $rows, $sessions, $clock->now()) + ['form' => $form, 'form_day' => DateValue::parse($form['date']), 'errors' => []]);
    }

    #[Route('/settings', name: 'app_exam_settings', methods: ['POST'])]
    public function settings(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ExamCandidateRepository $candidates, DistributionCopyRepository $copies, ExamSessionRows $rows, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        $form = [
            'kind' => PostValue::trimmed($request, 'kind'),
            'title' => PostValue::trimmed($request, 'title'),
            'duration' => PostValue::trimmed($request, 'duration'),
            'date' => PostValue::trimmed($request, 'date'),
            'time' => PostValue::trimmed($request, 'time'),
            'level' => PostValue::trimmed($request, 'level'),
            'behaviour' => PostValue::trimmed($request, 'behaviour'),
            'documents' => PostValue::trimmed($request, 'documents'),
            'productions' => array_values(PostValue::stringsByKey($request, 'production')),
        ];
        $now = $clock->now();
        [$settings, $errors] = ExamSettings::read($form['kind'], $form['title'], $form['duration'], $form['date'], $form['time'], $form['level'], $form['behaviour'], $form['documents'], $form['productions'], $now);
        if (null !== $settings) {
            try {
                $changed = $sessions->update($session, $settings, $me, $now);
                $this->addFlash('status', $changed ? 'Réglages de l’épreuve enregistrés.' : 'Rien à enregistrer : les réglages sont inchangés.');

                return $this->redirectToRoute('app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
            } catch (ExamRefused $refused) {
                $errors = ['form' => $refused->getMessage()];
            }
        }
        $distribution = $session->getDistribution();
        $progress = DistributionProgress::of($copies->countByState([$distribution])[(int) $distribution->getId()] ?? []);

        return $this->render('exam/show.html.twig', $this->sheet($session, $candidates, $progress, $rows, $sessions, $now) + ['form' => $form, 'form_day' => DateValue::parse($form['date']), 'errors' => $errors], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Each candidate's extra time (`extra[candidate id]`, a percent, empty for none), until their start. */
    #[Route('/extra-time', name: 'app_exam_extra_time', methods: ['POST'])]
    public function extraTime(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ExamCandidateRepository $candidates, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        $typed = PostValue::stringsById($request, 'extra');
        $now = $clock->now();
        $said = [];
        foreach ($candidates->findBySession($session) as $candidate) {
            $text = $typed[(int) $candidate->getId()] ?? null;
            if (null === $text || $candidate->hasStarted()) {
                continue;
            }
            $percent = '' === trim($text) ? 0 : (1 === preg_match('/^\d{1,3}$/', trim($text)) ? (int) trim($text) : -1);
            try {
                if ($sessions->setExtraTime($candidate, $percent, $me, $now)) {
                    $said[] = \sprintf('%s : %s', $candidate->getStudent()->getDisplayName(), 0 === $percent ? 'aucun' : '+ '.$percent.' %');
                }
            } catch (ExamRefused $refused) {
                $this->addFlash('status', $refused->getMessage());

                return $this->redirectToRoute('app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
            }
        }
        $this->addFlash('status', [] === $said ? 'Rien à enregistrer : les temps majorés sont inchangés.' : 'Temps majoré · '.implode(' ; ', $said).'.');

        return $this->redirectToRoute('app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
    }

    #[Route('/copies/{copy}/retry', name: 'app_exam_copy_retry', requirements: ['copy' => '\d+'], methods: ['POST'])]
    public function retry(#[MapEntity] ExamSession $session, #[MapEntity(id: 'copy')] DistributionCopy $copy, Request $request, Distributions $distributions, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        if ($copy->getDistribution() !== $session->getDistribution()) {
            throw new NotFoundHttpException('Not a copy of this exam.');
        }
        try {
            $distributions->retry($copy, $me);
            $this->addFlash('status', \sprintf('Copie du dossier de %s relancée.', Distributions::holderOf($copy)));
        } catch (DistributionRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
    }

    /** « Démarrer l'épreuve »: every candidate whose copy is ready and who has not started, at this instant. */
    #[Route('/start', name: 'app_exam_start', methods: ['POST'])]
    public function start(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);

        return $this->started($session, $sessions, null, $request, $clock, $me);
    }

    /** « Démarrer » on a candidate's line: an oral, a latecomer whose copy was made again. */
    #[Route('/candidates/{candidate}/start', name: 'app_exam_candidate_start', requirements: ['candidate' => '\d+'], methods: ['POST'])]
    public function startOne(#[MapEntity] ExamSession $session, #[MapEntity(id: 'candidate')] ExamCandidate $candidate, Request $request, ExamSessions $sessions, ClockInterface $clock, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $this->csrf($request, $session);
        if ($candidate->getSession() !== $session) {
            throw new NotFoundHttpException('Not a candidate of this exam.');
        }

        return $this->started($session, $sessions, $candidate, $request, $clock, $me);
    }

    #[Route('/delete', name: 'app_exam_delete', methods: ['GET', 'POST'])]
    public function delete(#[MapEntity] ExamSession $session, Request $request, ExamSessions $sessions, ExamCandidateRepository $candidates, #[CurrentUser] User $me): Response
    {
        $this->guard($session);
        $error = null;
        $typed = '';
        if ($sessions->hasStarted($session)) {
            $this->addFlash('status', 'L’épreuve a commencé : elle ne se supprime plus, ni ses dossiers, ni son journal.');

            return $this->redirectToRoute('app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
        }
        $made = \count(array_filter($candidates->findBySession($session), static fn (ExamCandidate $candidate): bool => null !== $candidate->getDossier()));
        $count = \count($candidates->findBySession($session));
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('exam-delete-'.$session->getId(), $request->request->getString('_token'))) {
                throw new NotFoundHttpException('A stale form.');
            }
            $typed = PostValue::trimmed($request, 'confirmTitle');
            $class = $session->getSchoolClass();
            $title = $session->getTitle();
            $error = $sessions->delete($session, $typed, $me);
            if (null === $error) {
                $this->addFlash('status', \sprintf('Épreuve « %s » supprimée, avec ses dossiers.', $title));

                return $this->redirectToRoute('app_teacher_class_exams', ['id' => $class->getId()], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('exam/delete.html.twig', [
            'session' => $session,
            'candidates' => $count,
            'dossiers' => $made,
            'error' => $error,
            'typed' => $typed,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** Sent back to the page that gave the start: the sheet, or the supervision (`from=live`). */
    private function started(ExamSession $session, ExamSessions $sessions, ?ExamCandidate $only, Request $request, ClockInterface $clock, User $me): Response
    {
        $now = $clock->now();
        try {
            $result = $sessions->start($session, $only, $me, $now);
            $count = \count($result['started']);
            $said = null === $only
                ? \sprintf('Épreuve démarrée à %s pour %d candidat%s.', FrenchFormat::clock($now), $count, $count > 1 ? 's' : '')
                : \sprintf('%s a commencé à %s.', $only->getStudent()->getDisplayName(), FrenchFormat::clock($now));
            if ([] !== $result['notReady']) {
                $said .= ' Copie pas prête, à démarrer seul une fois faite : '.implode(', ', $result['notReady']).'.';
            }
            $this->addFlash('status', $said);
        } catch (ExamRefused $refused) {
            $this->addFlash('status', $refused->getMessage());
        }

        return $this->redirectToRoute('live' === PostValue::trimmed($request, 'from') ? 'app_exam_live' : 'app_exam', ['id' => $session->getId()], Response::HTTP_SEE_OTHER);
    }

    /** @return array<string, mixed> */
    private function sheet(ExamSession $session, ExamCandidateRepository $candidates, DistributionProgress $progress, ExamSessionRows $rows, ExamSessions $sessions, \DateTimeImmutable $now): array
    {
        $list = $candidates->findBySession($session);
        $times = [];
        $startable = 0;
        $waiting = 0;
        foreach ($list as $candidate) {
            $time = ExamLocks::timeOf($candidate, $now);
            $times[(int) $candidate->getId()] = $time;
            if ($time->isWaiting() && null === $candidate->getAbsentAt()) {
                ++$waiting;
                $startable += null === $candidate->getDossier() ? 0 : 1;
            }
        }

        return [
            'session' => $session,
            'class' => $session->getSchoolClass(),
            'candidates' => $list,
            'times' => $times,
            'startable' => $session->isClosed() || $session->isSuspended() ? 0 : $startable,
            'waiting' => $waiting,
            'progress' => $progress,
            'state' => $rows->stateOf($session),
            'started' => $sessions->hasStarted($session),
            'kinds' => array_map(static fn (ExamKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()], ExamKind::cases()),
            'levels' => array_map(static fn (AssistanceLevel $level): array => ['value' => $level->value, 'label' => $level->label()], AssistanceLevel::cases()),
            'behaviours' => array_map(static fn (AccountingBehaviour $behaviour): array => ['value' => $behaviour->value, 'label' => $behaviour->label()], AccountingBehaviour::cases()),
            'productions' => ExamProduction::cases(),
        ];
    }

    /**
     * The settings as the form shows them.
     *
     * @return array{kind: string, title: string, duration: string, date: string, time: string, level: string, behaviour: string, documents: string, productions: list<string>}
     */
    private static function form(ExamSettings $settings): array
    {
        return [
            'kind' => $settings->kind->value,
            'title' => $settings->title,
            'duration' => (string) $settings->durationMinutes,
            'date' => $settings->scheduledAt->format('Y-m-d'),
            'time' => $settings->scheduledAt->format('H:i'),
            'level' => $settings->level->value,
            'behaviour' => $settings->behaviour->value,
            'documents' => $settings->allowedDocuments,
            'productions' => array_map(static fn (ExamProduction $production): string => $production->value, $settings->productions),
        ];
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
