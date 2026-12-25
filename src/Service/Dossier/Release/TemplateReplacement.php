<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Shared\ReleaseTask;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Shared\ReleaseTasks;
use App\Service\Shared\Storage\DossierFiles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The templates of the companies DeliveredVersions lists replaced in the common library (step 14.3, the user's decision of
 * 2026-12-25: Peyra is not used in class yet), by the work of steps 12.4 and 9D.P: every present version installed under the
 * same title (ReleaseVersionInstall), then for each its common missions made again on it and the former one deleted with
 * everything made from it (FormerVersionDeletion). A company thus always has a template, and nothing goes before its
 * present version is there. A library that has the present versions from the start has nothing to replace.
 *
 * An installation killed outright leaves the files it had written under a number no dossier will ever bear: a run begins by
 * deleting those the runs before it left, and no other - those of a number above the last one there was when it first began.
 */
final readonly class TemplateReplacement
{
    public const string TASK = 'replace-templates-2026-12-25';

    /** Its report is the numbers of the deleted dossiers whose files are still to delete. */
    public const string FILES_TASK = 'replace-templates-files-2026-12-25';

    /** Its report is the last dossier's number before the first run. */
    public const string START_TASK = 'replace-templates-start-2026-12-25';

    /** Who the histories name; the present versions are installed as every delivered template is (DeliveredTemplates::ACTOR). */
    public const string ACTOR = 'app:release:replace-templates';

    private ReleaseVersionInstall $install;
    private FormerVersions $versions;
    private FormerVersionDeletion $deletion;

    public function __construct(
        ReleaseVersionInstall $install,
        FormerVersions $versions,
        FormerVersionDeletion $deletion,
        DeliveredVersions $delivered,
        private ReleaseTasks $tasks,
        private DossierFiles $files,
        private DossierEraser $eraser,
        private Connection $connection,
    ) {
        $this->install = $install->replacing($delivered->replaced());
        $this->versions = $versions->of($this->install);
        $this->deletion = $deletion->of($this->versions, self::TASK, self::FILES_TASK, self::ACTOR);
    }

    public function task(): ?ReleaseTask
    {
        return $this->deletion->task();
    }

    /** What there is to replace, for the list of what goes. */
    public function versions(): FormerVersions
    {
        return $this->versions;
    }

    /**
     * Replaces what is left to replace, or takes up a run that stopped.
     *
     * @return array{done: bool, lines: list<string>} whether nothing is left to do, and what was done, in French
     */
    public function run(\DateTimeImmutable $now): array
    {
        $this->sweep($now);
        $installed = $this->install->run($now);
        $deleted = $this->deletion->run($now);

        return ['done' => $deleted['done'], 'lines' => [...$installed, ...$deleted['lines']]];
    }

    private function sweep(\DateTimeImmutable $now): void
    {
        $start = $this->tasks->find(self::START_TASK);
        if (true !== $start?->isDone()) {
            $last = $this->connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM dossier');
            $this->tasks->finish($this->tasks->begin(self::START_TASK, $now), $now, is_numeric($last) ? (string) $last : throw new \LogicException('A number.'));

            return;
        }
        $since = array_values(array_filter($this->files->dossiers(), static fn (int $id): bool => $id > (int) $start->getReport()));
        if ([] === $since) {
            return;
        }
        $gone = array_diff($since, $this->existing($since));
        // Read again with a lock: a dossier being made in a transaction not over yet has its row and is waited for. Only those, or a
        // dossier at work in a long transaction would be waited for too.
        foreach ([] === $gone ? [] : array_diff($gone, $this->existing($gone, ' LOCK IN SHARE MODE')) as $id) {
            $this->eraser->deleteFilesOf($id);
        }
    }

    /**
     * @param array<int> $ids
     *
     * @return list<int> those a dossier bears
     */
    private function existing(array $ids, string $lock = ''): array
    {
        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->connection->fetchFirstColumn('SELECT id FROM dossier WHERE id IN (?)'.$lock, [array_values($ids)], [ArrayParameterType::INTEGER]));
    }
}
