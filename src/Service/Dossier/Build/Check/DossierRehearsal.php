<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Check;

use App\Service\Shared\Storage\StorageGate;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * A dossier played in a transaction that is always rolled back (conception § 17.5.6, step 10.10): the automatic check
 * closes the template's exercise through the doors of the screens, reads what they wrote, and leaves no trace. The
 * documents storage refuses every write meanwhile (StorageGate) - rows roll back, files would not -, and the entity
 * manager is emptied after, what it held being rows that no longer exist.
 *
 * The doors nest their own transactions under it (DBAL 4 nests by savepoints): one that committed outside its nesting
 * would make the rehearsal's writes last, so within() checks that its transaction is still the one it began before rolling
 * back, and throws otherwise. Run by the scheduled command only: a rehearsed closing takes longer than a request's end.
 */
final readonly class DossierRehearsal
{
    public function __construct(
        private Connection $connection,
        private ManagerRegistry $registry,
        private StorageGate $gate,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function within(callable $work): mixed
    {
        if ($this->gate->isClosed()) {
            throw new \LogicException('A rehearsal does not run inside another one.');
        }
        $this->manager()->flush();
        $level = $this->connection->getTransactionNestingLevel();
        $this->connection->beginTransaction();
        $this->gate->close();
        $escaped = false;
        try {
            return $work();
        } finally {
            $this->gate->open();
            $escaped = $this->connection->getTransactionNestingLevel() <= $level;
            while ($this->connection->getTransactionNestingLevel() > $level) {
                $this->connection->rollBack();
            }
            if ($this->manager()->isOpen()) {
                $this->manager()->clear();
            } else {
                $this->registry->resetManager();
            }
            if ($escaped) {
                // Never caught by the check's lines: a write that outlived its rehearsal is a fault of Peyra, not of the template -
                // DossierBuildChecking logs it and keeps it as a red line, so it is not committed again every minute.
                throw new \LogicException('A door committed the rehearsal’s transaction: what it wrote stays.');
            }
        }
    }

    /** Whether a rehearsal is running now. */
    public function isRunning(): bool
    {
        return $this->gate->isClosed();
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('Doctrine’s manager is an entity manager.');
    }
}
