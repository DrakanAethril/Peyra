<?php

declare(strict_types=1);

namespace App\Service\Shared\Storage;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The files of a dossier - its pièces, the documents generated for it - and the only service that
 * writes to the documents storage (config/packages/flysystem.yaml).
 *
 * Every file lives under its dossier's prefix, `dossiers/<id>/<category>/<random>.<extension>`:
 * the key never carries a name a person typed (that one is kept in the database, beside the key),
 * and every reading takes the dossier with the key and refuses a key outside that dossier's prefix
 * - the files' half of « every business row carries its dossier ». Copying a dossier (distribution,
 * restore points, conception § 3 bis) copies its prefix and hands back the new key of each file.
 *
 * Beside them, `archives/<id>/`: the archives people took away (step 6.4a), one per person and dossier, replaced by
 * the next and deleted with the dossier (`deleteArchives()`).
 *
 * Files are deleted with their dossier only (`deleteAll()`), by a person's gesture - a template or
 * a dossier deleted, a dossier taken back to a restore point: nothing of a dossier that exists is ever
 * deleted automatically (CLAUDE.md). Those left where no dossier is stay (App\Service\Dossier\Copy\OrphanFiles lists them).
 *
 * While a dossier is rehearsed (StorageGate closed, step 10.10), every write and every deletion is refused.
 * While a release deletes dossiers in one transaction, the deletion of their files waits (StorageGate, step 9D.P).
 */
final readonly class DossierFiles
{
    private const string CATEGORY = '/^[a-z][a-z0-9-]{0,39}$/';
    private const string EXTENSION = '/^[a-z0-9]{1,8}$/';

    public function __construct(
        #[Target('documents.storage')]
        private FilesystemOperator $storage,
        private StorageGate $gate = new StorageGate(),
    ) {
    }

    /** `dossiers/12/` */
    public static function prefix(int $dossierId): string
    {
        if ($dossierId < 1) {
            throw new \InvalidArgumentException('A dossier id is positive.');
        }

        return 'dossiers/'.$dossierId.'/';
    }

    /**
     * Stores an uploaded file, after the policy accepted it, and answers its key.
     *
     * @throws UploadRefusal
     */
    public function storeUpload(int $dossierId, string $category, UploadedFile $file, UploadPolicy $policy): string
    {
        $this->gate->expectOpen();
        $policy->check($file);
        $extension = strtolower(pathinfo($file->getClientOriginalName(), \PATHINFO_EXTENSION));
        $key = $this->newKey($dossierId, $category, $extension);

        $stream = fopen($file->getPathname(), 'r');
        if (false === $stream) {
            throw new UploadRefusal('Le fichier n’a pas pu être reçu. Réessayez dans un instant.');
        }
        try {
            $this->storage->writeStream($key, $stream);
        } finally {
            fclose($stream);
        }

        return $key;
    }

    /** Stores bytes the application produced (a generated PDF, an export) and answers their key. */
    public function storeContents(int $dossierId, string $category, string $extension, string $contents): string
    {
        $this->gate->expectOpen();
        $key = $this->newKey($dossierId, $category, $extension);
        $this->storage->write($key, $contents);

        return $key;
    }

    public function read(int $dossierId, string $key): string
    {
        return $this->storage->read($this->owned($dossierId, $key));
    }

    /** @return resource */
    public function readStream(int $dossierId, string $key)
    {
        return $this->storage->readStream($this->owned($dossierId, $key));
    }

    public function exists(int $dossierId, string $key): bool
    {
        return $this->storage->fileExists($this->owned($dossierId, $key));
    }

    public function size(int $dossierId, string $key): int
    {
        return $this->storage->fileSize($this->owned($dossierId, $key));
    }

    /**
     * Copies every file of a dossier under another one's prefix, keeping each file's place inside
     * it, and answers the new key of each old key - the table the dossier copier rewrites the
     * copied rows' keys with.
     *
     * @return array<string, string> old key => new key
     */
    public function copyAll(int $fromDossierId, int $toDossierId): array
    {
        $this->gate->expectOpen();
        $from = self::prefix($fromDossierId);
        $to = self::prefix($toDossierId);
        if ($from === $to) {
            throw new \InvalidArgumentException('A dossier is not copied onto itself.');
        }

        $map = [];
        $listing = $this->storage->listContents(rtrim($from, '/'), true)
            ->filter(static fn (StorageAttributes $item): bool => $item->isFile())
            ->sortByPath();
        foreach ($listing as $item) {
            $old = $item->path();
            $new = $to.substr($old, \strlen($from));
            $this->storage->copy($old, $new);
            $map[$old] = $new;
        }

        return $map;
    }

    /**
     * The keys of every file of a dossier, sorted: what a return to a restore point compares with
     * the keys its copy brings, to delete the files no row names any more.
     *
     * @return list<string>
     */
    public function keys(int $dossierId): array
    {
        $keys = [];
        foreach ($this->storage->listContents(rtrim(self::prefix($dossierId), '/'), true)->sortByPath() as $item) {
            if ($item->isFile()) {
                $keys[] = $item->path();
            }
        }

        return $keys;
    }

    /** @return array<string, int|null> when each file of a dossier was written there, by key; null when the storage does not say */
    public function dates(int $dossierId): array
    {
        $dates = [];
        foreach ($this->storage->listContents(rtrim(self::prefix($dossierId), '/'), true)->sortByPath() as $item) {
            if ($item->isFile()) {
                $dates[$item->path()] = $item->lastModified();
            }
        }

        return $dates;
    }

    /** @return list<int> the numbers of the dossiers that have files, whether they still exist or not */
    public function dossiers(): array
    {
        $numbers = [];
        foreach ($this->storage->listContents('dossiers', false) as $item) {
            if ($item->isDir() && 1 === preg_match('#/([1-9]\d*)$#', $item->path(), $found)) {
                $numbers[] = (int) $found[1];
            }
        }
        sort($numbers);

        return $numbers;
    }

    /**
     * Deletes some files of a dossier, each key checked to be one of its own: the files a return to
     * a restore point replaced, or those of a copy that failed.
     *
     * @param list<string> $keys
     */
    public function deleteKeys(int $dossierId, array $keys): void
    {
        $this->gate->expectOpen();
        foreach ($keys as $key) {
            $this->storage->delete($this->owned($dossierId, $key));
        }
    }

    /**
     * Deletes every file of a dossier and answers how many there were: the dossier is deleted, or
     * its content is about to be replaced by a restore point's (App\Service\Dossier\Copy\DossierEraser).
     */
    public function deleteAll(int $dossierId): int
    {
        $this->gate->expectOpen();
        if ($this->gate->holdsBack($dossierId)) {
            return 0;
        }
        $prefix = rtrim(self::prefix($dossierId), '/');
        $count = 0;
        foreach ($this->storage->listContents($prefix, true) as $item) {
            if ($item->isFile()) {
                ++$count;
            }
        }
        if ($count > 0) {
            $this->storage->deleteDirectory($prefix);
        }

        return $count;
    }

    /**
     * Stores the archive a person takes away (step 6.4a), read from the disk as a stream, and answers its key,
     * `archives/<id>/<random>.zip`: outside the dossier's own prefix, so that no copy carries it and no return to
     * a restore point deletes it.
     */
    public function storeArchive(int $dossierId, string $path): string
    {
        $this->gate->expectOpen();
        $key = self::archivePrefix($dossierId).bin2hex(random_bytes(16)).'.zip';
        $stream = fopen($path, 'r') ?: throw new \RuntimeException('The archive cannot be read.');
        try {
            $this->storage->writeStream($key, $stream);
        } finally {
            // The S3 client closes the stream it was given.
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }

        return $key;
    }

    /** @return resource */
    public function readArchive(int $dossierId, string $key)
    {
        return $this->storage->readStream(self::ownedArchive($dossierId, $key));
    }

    /**
     * Deletes the archives of a dossier that no asking names any more: the one a next replaces, those of an account
     * deleted since or of a preparation killed after its upload.
     *
     * @param list<string> $kept the keys still named
     */
    public function sweepArchives(int $dossierId, array $kept): void
    {
        $this->gate->expectOpen();
        foreach ($this->storage->listContents(rtrim(self::archivePrefix($dossierId), '/'), true)->toArray() as $item) {
            if ($item->isFile() && !\in_array($item->path(), $kept, true)) {
                $this->storage->delete($item->path());
            }
        }
    }

    /** An archive nobody waits for any more. */
    public function deleteArchive(int $dossierId, string $key): void
    {
        $this->gate->expectOpen();
        $this->storage->delete(self::ownedArchive($dossierId, $key));
    }

    /** Every archive of a dossier that is deleted. */
    public function deleteArchives(int $dossierId): void
    {
        $this->gate->expectOpen();
        if ($this->gate->holdsBack($dossierId)) {
            return;
        }
        $prefix = rtrim(self::archivePrefix($dossierId), '/');
        foreach ($this->storage->listContents($prefix, true) as $item) {
            if ($item->isFile()) {
                $this->storage->deleteDirectory($prefix);

                return;
            }
        }
    }

    private static function archivePrefix(int $dossierId): string
    {
        return 'archives/'.substr(self::prefix($dossierId), \strlen('dossiers/'));
    }

    private static function ownedArchive(int $dossierId, string $key): string
    {
        if (1 !== preg_match('#^'.self::archivePrefix($dossierId).'[0-9a-f]{32}\.zip$#', $key)) {
            throw new \InvalidArgumentException(\sprintf('The key "%s" is not an archive of dossier %d.', $key, $dossierId));
        }

        return $key;
    }

    /** The key, once it is known to belong to the dossier. */
    public function owned(int $dossierId, string $key): string
    {
        $prefix = self::prefix($dossierId);
        if (!str_starts_with($key, $prefix) || str_contains($key, '..') || str_contains($key, '\\') || str_contains($key, '//')) {
            throw new \InvalidArgumentException(\sprintf('The key "%s" is not a file of dossier %d.', $key, $dossierId));
        }

        return $key;
    }

    private function newKey(int $dossierId, string $category, string $extension): string
    {
        if (1 !== preg_match(self::CATEGORY, $category)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a file category.', $category));
        }
        $extension = strtolower($extension);
        if (1 !== preg_match(self::EXTENSION, $extension)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a file extension.', $extension));
        }

        return self::prefix($dossierId).$category.'/'.bin2hex(random_bytes(16)).'.'.$extension;
    }
}
