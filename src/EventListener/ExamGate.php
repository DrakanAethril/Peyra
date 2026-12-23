<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Controller\Dossier\TakeAwayController;
use App\Entity\Dossier\Dossier;
use App\Service\Exam\ExamLock;
use App\Service\Exam\ExamLocks;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The barrier of an exam candidate's dossier (lot 6, step 6.1b), at the entrance of every request on
 * it, whatever each controller checks - the time is read from the candidate's facts at each request
 * (ExamLocks), nothing waits for a scheduled task, Mercure or a browser:
 *
 * - before the candidate's start, the candidate is shown the waiting page and nothing else (a page of
 *   the dossier asked for is sent there, any other request answers 409); the teacher reads and prepares;
 * - while it runs, the candidate works; anybody else's write answers 409; during a suspension, the
 *   candidate's writes too;
 * - once it is over (handed in, or the deadline passed), every write answers 409, whoever sends it - but
 *   the candidate's write that arrives within the grace seconds after the deadline.
 *
 * The candidate's exam routes (waiting page, state, hand-in) are exempt; the mission's own task ticks and
 * « Rendre la mission » are refused in an exam dossier: the exam is handed in by « Rendre mon travail ».
 * Runs after DossierRouteListener has opened the dossier, beside RestorationInProgressListener.
 */
final readonly class ExamGate
{
    /** The candidate's own exam routes, which answer whatever the time. */
    public const array EXAM_ROUTES = ['app_exam_waiting', 'app_exam_state', 'app_exam_submit'];

    /** The posts that write nothing in the dossier: read as a reading (« Préparer l'archive », step 6.4a, whose own rule refuses the candidate until their end). */
    public const array READING_ROUTES = [TakeAwayController::PREPARE];

    private const string WAITING = 'L’épreuve n’a pas commencé : attendez le signal de votre enseignant.';

    /** The mission's gestures an exam replaces. */
    private const array MISSION_ROUTES = ['app_mission_play_task', 'app_mission_play_submit'];

    public function __construct(private ExamLocks $exams, private Security $security, private ClockInterface $clock, private UrlGeneratorInterface $urls)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 2)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $dossier = $request->attributes->get('dossier');
        $route = $request->attributes->get('_route');
        if (!$dossier instanceof Dossier || \in_array($route, self::EXAM_ROUTES, true)) {
            return;
        }
        $lock = $this->exams->of($dossier, $this->clock->now());
        if (null === $lock) {
            return;
        }
        // Somebody inside the candidate's account (« Se connecter en tant que ») is not the candidate (step 6.1c).
        $user = $this->security->isGranted('IS_IMPERSONATOR') ? null : $this->security->getUser();
        $refusal = self::refusal($lock, $user, $request->isMethodSafe() || \in_array($route, self::READING_ROUTES, true), \in_array($route, self::MISSION_ROUTES, true));
        if (null === $refusal) {
            return;
        }
        $wantsPage = $request->isMethod('GET') && !$request->headers->has('Turbo-Frame') && !$request->isXmlHttpRequest()
            && str_contains((string) $request->headers->get('Accept', 'text/html'), 'text/html');
        $event->setResponse(self::WAITING === $refusal && $wantsPage
            ? new RedirectResponse($this->urls->generate('app_exam_waiting', ['dossier' => $dossier->getId()]))
            : new Response($refusal, Response::HTTP_CONFLICT, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }

    /** The sentence that refuses the request, or null when it passes. */
    public static function refusal(ExamLock $lock, ?object $user, bool $reading, bool $missionGesture): ?string
    {
        $time = $lock->time;
        $candidate = $lock->isCandidate($user);
        if ($missionGesture) {
            return 'Pendant une épreuve, le travail se rend par « Rendre mon travail ».';
        }
        if ($time->isWaiting()) {
            return $candidate ? self::WAITING : null;
        }
        if ($reading) {
            return null;
        }
        if ($time->isFinished() && !($candidate && $time->acceptsWrite())) {
            return 'Épreuve terminée : le dossier est figé.';
        }
        if ($time->isSuspended()) {
            return 'Épreuve suspendue par votre enseignant : rien ne s’enregistre pendant la suspension.';
        }

        return $candidate ? null : 'Épreuve en cours : seul le candidat travaille dans son dossier.';
    }
}
