<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Service\Mission\Follow\PieceDispatchQueue;
use App\Service\Mission\Follow\PieceDispatchRunner;
use App\Service\Shared\Background\WorkBudget;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Serves the dossiers of the pièces a request sent or looked at, once its answer has left
 * (kernel.terminate), one dossier after the other while the request's WorkBudget lasts; the
 * follow-up page asks again while some are left, app:distribution:advance finishes the rest.
 */
final readonly class PieceDispatchWorkListener
{
    public function __construct(
        private PieceDispatchQueue $queue,
        private PieceDispatchRunner $runner,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        $budget = WorkBudget::startingNow($this->clock);
        foreach ($this->queue->take() as $id) {
            while ($budget->allowsMore() && $this->runner->pass($id)) {
                // one dossier per pass
            }
        }
    }
}
