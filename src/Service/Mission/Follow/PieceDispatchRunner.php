<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Repository\Document\PieceDispatchRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Shared\Background\TransactionRetry;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Serves the dossiers of a pièce sent to a class in the background - after the answer of the
 * request that sent it or of its follow-up page (PieceDispatchWorkListener), or by
 * app:distribution:advance for what a stopped worker left -, one dossier per pass, under the
 * dispatch's lock (LOCK_DSN), read again under it. A transaction the database gave up is made again
 * (TransactionRetry); a failure is logged at error level and said on that dossier, the others go
 * on. Each pass tells the follow-up pages of the distribution (MissionFollowLive).
 */
final readonly class PieceDispatchRunner
{
    public function __construct(
        private LockFactory $locks,
        private EntityManagerInterface $entityManager,
        private TransactionRetry $retry,
        private PieceDispatchRepository $dispatches,
        private PieceDispatches $doors,
        private MissionAssignmentRepository $assignments,
        private MissionFollowLive $live,
        private LoggerInterface $logger,
    ) {
    }

    /** Serves one dossier; false when there was nothing to do here (all served, or held by the other side). */
    public function pass(int $dispatchId): bool
    {
        $lock = $this->locks->createLock(PieceDispatches::lockName($dispatchId), 300.0);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            $dispatch = $this->dispatches->find($dispatchId);
            if (null === $dispatch) {
                return false;
            }
            $this->entityManager->refresh($dispatch);
            if (!$dispatch->isRunning()) {
                return false;
            }
            try {
                $this->retry->run(function () use ($dispatchId): void {
                    $dispatch = $this->dispatches->find($dispatchId);
                    if (null !== $dispatch) {
                        $this->entityManager->refresh($dispatch);
                        $this->doors->deliverNext($dispatch);
                    }
                });
            } catch (\Throwable $exception) {
                $this->logger->error('Pièce dispatch {dispatch} not delivered: {message}', ['dispatch' => $dispatchId, 'message' => $exception->getMessage(), 'exception' => $exception]);
                $this->retry->recover();
                $dispatch = $this->dispatches->find($dispatchId);
                if (null === $dispatch) {
                    return true;
                }
                $this->doors->fail($dispatch);
            }
            $dispatch = $this->dispatches->find($dispatchId);
            foreach (null === $dispatch ? [] : $this->assignments->findBy(['distribution' => $dispatch->getDistribution()]) as $assignment) {
                $this->live->announce($assignment);
            }

            return true;
        } finally {
            $lock->release();
        }
    }
}
