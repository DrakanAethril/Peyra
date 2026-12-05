<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Mission\SageDeposit;
use App\Service\Accounting\Fec\Deposit\FecDepositRefused;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Shared\Background\TransactionRetry;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Makes a Sage deposit in the background - after the answer of the request that received it
 * (SageDepositWorkListener), or by app:sage-deposits:advance for what a stopped worker left -,
 * under the deposit's lock and the copy's (RestoreRunner::lockName(): a return to a restore point or
 * a point posed on the copy never runs while it is copied), in its own transaction.
 *
 * A pass the database gave up is run again (TransactionRetry). A pass that fails otherwise says so
 * on the deposit's line - « Relancer » -, logged at error level unless a door of the plan refused
 * it (then the depositor reads why), never retried on its own.
 */
final readonly class SageDepositRunner
{
    public const string FAILURE = 'Le dépôt n’a pas pu être fabriqué sur une erreur inattendue. Relancez-le ; s’il échoue de nouveau, signalez le fichier.';

    public function __construct(
        private LockFactory $locks,
        private ManagerRegistry $registry,
        private TransactionRetry $retry,
        private SageDeposits $deposits,
        private LoggerInterface $logger,
    ) {
    }

    public static function lockName(int $depositId): string
    {
        return 'sage-deposit-'.$depositId;
    }

    /** Makes the deposit if it is waiting and nobody holds it; true when it was made. */
    public function make(int $depositId, \DateTimeImmutable $now): bool
    {
        $deposit = $this->registry->getManager()->find(SageDeposit::class, $depositId);
        if (!$deposit instanceof SageDeposit || !$deposit->isWaiting()) {
            return false;
        }
        $copyId = (int) $deposit->getCopy()->getId();
        $lock = $this->locks->createLock(self::lockName($depositId), 600.0);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            $copyLock = $this->locks->createLock(RestoreRunner::lockName($copyId), 600.0);
            if (!$copyLock->acquire()) {
                return false;
            }
            try {
                return $this->retry->run(fn (): bool => $this->deposits->make($depositId, $now));
            } catch (\Throwable $exception) {
                if (!$exception instanceof FecDepositRefused) {
                    $this->logger->error('Sage deposit {deposit} failed: {message}', ['deposit' => $depositId, 'message' => $exception->getMessage(), 'exception' => $exception]);
                }
                $this->fail($depositId, $exception instanceof FecDepositRefused ? $exception->getMessage() : self::FAILURE, $now);

                return false;
            } finally {
                $copyLock->release();
            }
        } finally {
            $lock->release();
        }
    }

    private function fail(int $depositId, string $why, \DateTimeImmutable $now): void
    {
        $this->retry->recover();
        $entityManager = $this->registry->getManager();
        $deposit = $entityManager->find(SageDeposit::class, $depositId);
        if (null === $deposit) {
            return;
        }
        $deposit->fail($why, $now);
        $entityManager->flush();
    }
}
