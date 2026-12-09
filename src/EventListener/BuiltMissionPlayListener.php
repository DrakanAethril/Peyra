<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Mission\AnswerKey\BuiltMissionQueue;
use App\Service\Mission\AnswerKey\BuiltMissions;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Plays the answer keys of the missions the connector wrote in a request, once its answer has left (kernel.terminate),
 * within the same twelve seconds as the constructions (WorkBudget): app:dossier-build:advance, every minute, takes up
 * what is left.
 */
final readonly class BuiltMissionPlayListener
{
    public function __construct(
        private BuiltMissionQueue $queue,
        private BuiltMissions $missions,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        foreach ($this->queue->take() as $id) {
            $this->missions->play($id, $this->clock->now());
        }
    }
}
