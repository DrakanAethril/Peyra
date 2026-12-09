<?php

declare(strict_types=1);

namespace App\Service\Shared\Storage;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether the documents storage takes writes now. Closed only while a dossier is rehearsed in a transaction that is
 * always rolled back (App\Service\Dossier\Build\Check\DossierRehearsal, conception § 17.5.6): rows roll back, files would
 * not, so DossierFiles refuses every write - and every deletion - until the rehearsal is over. Open otherwise, and again
 * at each request's end (ResetInterface).
 */
final class StorageGate implements ResetInterface
{
    private bool $closed = false;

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

    public function reset(): void
    {
        $this->closed = false;
    }
}
