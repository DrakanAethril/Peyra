<?php

declare(strict_types=1);

namespace App\Service\Shared\Storage;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the documents storage takes writes now. Closed only while a dossier is rehearsed in a transaction that is
 * always rolled back (App\Service\Dossier\Build\Check\DossierRehearsal, conception § 17.5.6): rows roll back, files would
 * not, so DossierFiles refuses every write - and every deletion - until the rehearsal is over. Open otherwise, and again
 * at each request's end (ResetInterface).
 *
 * It also holds deletions back (step 9D.P): dossiers deleted in a transaction that may still fail or be cut short keep
 * their files until it is committed; the caller, handed their numbers, deletes the files then.
 */
final class StorageGate implements ResetInterface
{
    private bool $closed = false;

    /** @var array<int, true>|null by dossier, those whose files are to delete later; null: a deletion is done at once */
    private ?array $held = null;

    public function close(): void
    {
        $this->closed = true;
    }

    public function open(): void
    {
        $this->closed = false;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** @throws StorageClosed while a rehearsal runs */
    public function expectOpen(): void
    {
        if ($this->closed) {
            throw new StorageClosed('Le stockage des documents n’écrit rien pendant une répétition : ce geste écrirait un fichier qu’aucune annulation ne reprend.');
        }
    }

    /**
     * Runs the work with every deletion of a whole dossier's files (`deleteAll()`, `deleteArchives()`) held back.
     *
     * @return list<int> the dossiers whose files are now to delete
     */
    public function holdingDeletionsBack(callable $work): array
    {
        $this->held = [];
        try {
            $work();

            return array_keys($this->held);
        } finally {
            $this->held = null;
        }
    }

    /** Whether the deletion of this dossier's files is held back: it is then noted, and not to be done. */
    public function holdsBack(int $dossierId): bool
    {
        if (null === $this->held) {
            return false;
        }
        $this->held[$dossierId] = true;

        return true;
    }

    public function reset(): void
    {
        $this->closed = false;
        $this->held = null;
    }
}
