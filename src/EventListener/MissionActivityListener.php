<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Follow\MissionFollowLive;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A student's activity in a dossier that plays a mission, for the live follow-up (step 2.10): once
 * the answer has left, a gesture (any request that is not a reading) - or a reading, at most once a
 * minute - is noted on the dossier's MissionProgress with the count of tasks done now
 * (StudentMissions::noteActivity()), and the follow-up's topic is told that something moved
 * (MissionFollowLive: no name crosses it). A teacher's requests are not the student's activity. A
 * failure here is a warning: the follow-up is a comfort, the student's gesture is already made. An exam's
 * waiting page and the state its pages read again are not activity.
 */
final readonly class MissionActivityListener
{
    private const int READING_EVERY_SECONDS = 60;

    public function __construct(
        private Security $security,
        private CurrentMission $current,
        private MissionProgressRepository $progresses,
        private MissionPlay $play,
        private StudentMissions $missions,
        private DossierContext $context,
        private MissionFollowLive $live,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $dossier = $request->attributes->get('dossier');
        $user = $this->security->getUser();
        if (!$dossier instanceof Dossier || $event->getResponse()->getStatusCode() >= 400 || !$user instanceof User || !$user->isStudent()) {
            return;
        }
        // An exam page reading its time is no gesture (lot 6, step 6.1b): the follow-up would think the student active.
        if (\in_array($request->attributes->get('_route'), ['app_exam_state', 'app_exam_waiting'], true)) {
            return;
        }
        $assignment = $this->current->assignmentOf($dossier);
        if (null === $assignment) {
            return;
        }
        $now = $this->clock->now();
        try {
            $progress = $this->progresses->findOneFor($assignment, $dossier);
            $last = $progress?->getLastActiveAt();
            if ($request->isMethodSafe() && null !== $last && $now->getTimestamp() - $last->getTimestamp() < self::READING_EVERY_SECONDS) {
                return;
            }
            $tasks = $this->context->within($dossier, fn (): array => $this->play->tasks($assignment, $dossier, $progress));
            $this->missions->noteActivity($assignment, $dossier, \count(array_filter($tasks, static fn (array $task): bool => $task['done'])), $now);
            $this->live->announce($assignment);
        } catch (\Throwable $exception) {
            $this->logger->warning('Mission activity of dossier {dossier} not noted: {message}', ['dossier' => $dossier->getId(), 'message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }
}
