<?php

declare(strict_types=1);

namespace App\Service\Shared\Background;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverError;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Re-issues a unit of background work whose transaction the database gave up - a deadlock, a lock
 * wait timed out -, as InnoDB asks of its clients. Two copies or returns of **different** dossiers
 * at the same moment (the request's kernel.terminate and the scheduled command) delete and insert
 * next to each other on the `dossier_id` indexes under REPEATABLE READ's next-key locks, and one
 * of them is chosen as the victim (step 1.10c, reproduced with four concurrent returns).
 *
 * Two traps of that victim, both met: InnoDB rolls the whole transaction back, its savepoints
 * with it, so the nested transaction's `ROLLBACK TO SAVEPOINT DOCTRINE_2` fails and hides the
 * deadlock (« SAVEPOINT DOCTRINE_2 does not exist », the deadlock among its previous exceptions);
 * and DBAL then keeps counting a transaction that no longer exists - every later « transaction »
 * of the worker would be a savepoint in autocommit. recover() closes such a connection: the next
 * statement opens a fresh one at level 0.
 *
 * The work reads again what it needs at each attempt (ids, never entities of a previous attempt).
 *
 * The victim waits longer at each attempt (pause()): its rival is often a whole dossier copied in
 * one transaction, seconds long, and three attempts a few tenths of a second apart all met it again
 * - a distribution's copy said « en échec » for nothing (two progress pages making copies at the
 * same moment, year played of step 7.7).
 */
final readonly class TransactionRetry
{
    public const int ATTEMPTS = 6;

    /** MariaDB's ER_AUTOINC_READ_FAILED, what a deadlock victim of the AUTO-INC lock is told. */
    private const int AUTO_INCREMENT_READ_FAILED = 1467;

    /** @param int $pauseUnit milliseconds, the scale of pause() (0 in the unit tests) */
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $registry,
        private int $pauseUnit = 400,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            $level = $this->connection->getTransactionNestingLevel();
            try {
                return $work();
            } catch (\Throwable $exception) {
                if ($level > 0 || $attempt >= self::ATTEMPTS || !self::retryable($exception)) {
                    throw $exception;
                }
                $this->recover();
                usleep(self::pause($attempt, $this->pauseUnit) * 1000);
            }
        }
    }

    /**
     * After a failure, outside any transaction of the caller's: a connection at level 0 and an
     * entity manager that flushes again, with nothing stale in it.
     */
    public function recover(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->close();
        }
        if ($this->entityManager->isOpen()) {
            $this->entityManager->clear();
        } else {
            $this->registry->resetManager();
        }
    }

    /**
     * Milliseconds to wait after a failed attempt: between half a unit and a unit times the attempt,
     * drawn so that two victims do not come back together (400 ms: at most 6 s over five waits).
     */
    public static function pause(int $attempt, int $unit): int
    {
        return random_int(intdiv($attempt * $unit, 2), $attempt * $unit);
    }

    /**
     * Whether the database gave the transaction up, the exception itself or one it hides.
     *
     * A deadlock met while waiting for a table's AUTO-INC lock (two `INSERT … SELECT` copies at the
     * same moment) is not answered 1213: MariaDB rolls the transaction back as a deadlock victim
     * but says « 1467 Failed to read auto-increment value from storage engine », which DBAL does not
     * class as retryable - 34 copies of an exam of 35 made, the 35th « en échec » (step 6.5b).
     */
    public static function retryable(\Throwable $exception): bool
    {
        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof RetryableException) {
                return true;
            }
            if ($cause instanceof DriverError && self::AUTO_INCREMENT_READ_FAILED === $cause->getCode()) {
                return true;
            }
        }

        return false;
    }
}
