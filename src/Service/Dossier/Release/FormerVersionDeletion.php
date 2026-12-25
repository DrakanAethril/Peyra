<?php

declare(strict_types=1);

namespace App\Service\Dossier\Release;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Entity\Shared\ReleaseTask;
use App\Enum\Audit\AuditAction;
use App\Enum\Regulatory\RegulatoryOrigin;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Library\TemplateDeletion;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamSessions;
use App\Service\Mission\MissionEraser;
use App\Service\Mission\Release\ReleaseMissionInstall;
use App\Service\Shared\Background\TransactionRetry;
use App\Service\Shared\ReleaseTasks;
use App\Service\Shared\Storage\StorageGate;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseError;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The former versions of Menuiserie Vasseur and Expertise Trois Rivières deleted from the common library with everything
 * made from them (step 9D.P, the user's decision of 2026-12-24: Peyra is not used in production yet, one version of each
 * company is kept). What goes is what FormerVersions traces, through the doors a person's gesture goes through; a doubt is
 * kept and named. A former version whose present one is not in the library waits for it: a company always keeps a template.
 *
 * Each version goes in one transaction with what the task says of it: nobody ever sees half of it, and a run cut short
 * leaves it whole or gone. The files cannot roll back: they go once it is committed, their dossiers written in the same
 * transaction, and those a run could not delete are the next one's.
 *
 * of() is the same deletion for other versions, under tasks and a name of its own (step 14.3, TemplateReplacement).
 */
final readonly class FormerVersionDeletion
{
    public const string TASK = 'delete-former-versions-2026-12';

    /** Its report is the numbers of the deleted dossiers whose files are still to delete. */
    public const string FILES_TASK = 'delete-former-versions-files-2026-12';

    /** Who the histories name. */
    public const string ACTOR = 'app:release:delete-former-versions';

    /** The title step 12.4 gave the present version of a former one somebody had changed. */
    private const string CORRECTED = ' (version corrigée)';

    /** How many times the library is read again before the rest is left to the next run. */
    private const int PASSES = 4;

    /** What a report's column holds, in bytes. */
    private const int REPORT = 60000;

    public function __construct(
        private FormerVersions $versions,
        private ReleaseMissionInstall $missionInstall,
        private ReleaseTasks $tasks,
        private ExamLocks $examLocks,
        private ExamSessions $examSessions,
        private ExamSessionRepository $sessions,
        private Distributions $distributions,
        private DossierEraser $eraser,
        private MissionEraser $missionEraser,
        private MissionRepository $missions,
        private TemplateDeletion $templateDeletion,
        private DossierRepository $dossiers,
        private AuditTrail $auditTrail,
        private StorageGate $gate,
        private TransactionRetry $retry,
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private string $task = self::TASK,
        private string $filesTask = self::FILES_TASK,
        private string $actor = self::ACTOR,
    ) {
    }

    public function of(FormerVersions $versions, string $task, string $filesTask, string $actor): self
    {
        return clone($this, ['versions' => $versions, 'task' => $task, 'filesTask' => $filesTask, 'actor' => $actor]);
    }

    public function task(): ?ReleaseTask
    {
        return $this->tasks->find($this->task);
    }

    /** @return list<string> the regulatory values of 01/12/2026 an administrator typed: the present versions read that day's, and nothing here touches them */
    public function typedValues(): array
    {
        return array_map(static fn (mixed $key): string => \is_string($key) ? $key : '', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT value_key FROM regulatory_value WHERE origin = ? AND effective_from = ? ORDER BY value_key',
            [RegulatoryOrigin::Administrator->value, '2026-12-01'],
        ));
    }

    /**
     * Deletes each former version whose present one is there, or takes up a run that stopped.
     *
     * @return array{done: bool, lines: list<string>} whether nothing is left to do, and what became of each version, in French
     */
    public function run(\DateTimeImmutable $now): array
    {
        $this->tasks->begin($this->task, $now);
        $lines = [];
        $waiting = false;
        foreach ($this->versions->read() as $version) {
            if ($version->waits()) {
                $waiting = true;
                $lines[] = \sprintf('%s : rien n’est effacé, la version actuelle n’est pas dans la bibliothèque commune', $version->title);
                continue;
            }
            $line = $this->replace($version, $now);
            if (null !== $line) {
                $lines[] = $line;
            } elseif (!str_contains($this->task()?->getReport() ?? '', $version->title.' :')) {
                $lines[] = $version->title.' : aucune ancienne version, rien à effacer';
            }
        }
        // The site is open meanwhile: what was made from a former version while it was going is not in what was read, and has
        // lost its link with it. Its trail still names it.
        for ($pass = 1; [] !== ($late = $this->late()) && $pass < self::PASSES; ++$pass) {
            foreach ($late as $version) {
                $lines[] = (string) $this->replace($version, $now);
            }
        }
        $lines = [...$lines, ...$this->versions->doubts()];
        $filesGone = $this->deleteFiles();
        $done = !$waiting && [] === $late && $filesGone;
        if ($done) {
            $said = $this->task()?->getReport();
            $this->tasks->finish($this->tasks->begin($this->filesTask, $now), $now, '');
            $this->tasks->finish($this->tasks->begin($this->task, $now), $now, self::report($said, ...array_filter($lines, static fn (string $line): bool => !str_contains($said ?? '', $line))));
        }

        return ['done' => $done, 'lines' => $lines];
    }

    /** The common missions made again on the present version, then the former one deleted; null when there was nothing. */
    private function replace(FormerVersion $version, \DateTimeImmutable $now): ?string
    {
        $this->reinstallMissions($version, $now);
        $line = $this->retry->run(fn (): ?string => $this->delete($version->key, $now));
        $this->entityManager->clear();

        return $line;
    }

    /** @return list<FormerVersion> those that still have something to delete, and nothing to wait for */
    private function late(): array
    {
        return array_values(array_filter($this->versions->read(), static fn (FormerVersion $one): bool => !$one->isEmpty() && !$one->waits()));
    }

    /**
     * A common mission on the former version - installed there when the present one was missing - is installed again on
     * the present one first: every common mission is there afterwards.
     */
    private function reinstallMissions(FormerVersion $version, \DateTimeImmutable $now): void
    {
        $common = [];
        foreach ($version->missions as $id) {
            $mission = $this->missions->find($id) ?? throw new \LogicException('Just read.');
            if ($mission->isCommon()) {
                $common[] = $mission;
            }
        }
        $keys = array_values(array_filter(array_map(static fn (Mission $mission): ?string => $mission->getDeliveredAs(), $common)));
        $names = array_map(static fn (Mission $mission): string => \sprintf('%s (%s)', $mission->getTitle(), $mission->getTemplate()?->getCompany()->getDenomination()), $common);
        if ([] !== $keys) {
            $this->connection->transactional(function () use ($version, $keys): void {
                $this->connection->executeStatement('UPDATE mission SET delivered_as = NULL WHERE id IN (?)', [$version->missions], [ArrayParameterType::INTEGER]);
                foreach ($keys as $key) {
                    $this->tasks->forget(ReleaseMissionInstall::TASK_PREFIX.$key);
                }
            });
        }
        // Those unmarked by a run that stopped here are pending too.
        if ([] !== array_intersect($names, $this->missionInstall->pending())) {
            $said = $this->missionInstall->run($now);
            $left = array_intersect($names, $this->missionInstall->pending());
            if ([] !== $left) {
                throw new \RuntimeException(\sprintf('Les missions communes de l’ancienne version de « %s » n’ont pas pu être refaites sur la version actuelle, elle est gardée : %s', $version->title, implode(' ; ', [...$said['failed'], ...$said['waiting']])));
            }
        }
    }

    /** Everything of the version, its title given to the present one and what the task says of it, together; null when there is nothing. */
    private function delete(string $key, \DateTimeImmutable $now): ?string
    {
        $this->entityManager->clear();
        // Each statement reads what is committed: under the default level, MariaDB refuses to delete a row changed since the
        // transaction's first reading, and a class typing in these dossiers made every attempt fail.
        $this->connection->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);
        $this->connection->beginTransaction();
        try {
            $version = $this->locked($key);
            $said = $version->isEmpty() ? [] : [\sprintf('%s : ancienne version effacée (%s)', $version->title, self::counts($version))];
            $files = $this->gate->holdingDeletionsBack(function () use ($version): void {
                $this->examLocks->liftedForReleaseReset(fn () => $this->erase($version));
            });
            $retitled = $this->retitle($version);
            if (null !== $retitled) {
                $said[] = $version->title.' : '.$retitled;
            }
            if ([] !== $files) {
                $this->tasks->note($this->filesTask, $now, implode(' ', [...$this->filesLeft(), ...$files]));
            }
            if ([] !== $said) {
                $this->tasks->note($this->task, $now, self::report($this->task()?->getReport(), ...$said));
            }
            $this->connection->commit();

            return [] === $said ? null : implode("\n", $said);
        } catch (\Throwable $failure) {
            while ($this->connection->isTransactionActive()) {
                try {
                    $this->connection->rollBack();
                } catch (\Throwable) {
                    break; // a deadlock's victim: TransactionRetry closes the connection
                }
            }
            throw $failure;
        } finally {
            try {
                $this->connection->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
            } catch (DatabaseError) {
                // a lost connection: the next one opens at the default level
            }
        }
    }

    /**
     * The version as it is now, every dossier it takes locked: what somebody writes in one of them, or makes from one of them,
     * waits for the end of the deletion, then finds it gone.
     */
    private function locked(string $key): FormerVersion
    {
        $held = [];
        while (true) {
            // Read again: what the library held a moment ago may have moved.
            $version = array_find($this->versions->read(), static fn (FormerVersion $one): bool => $key === $one->key) ?? throw new \LogicException('Just read.');
            if ($version->waits()) {
                throw new \RuntimeException(\sprintf('La version actuelle de « %s » n’est plus dans la bibliothèque commune.', $version->title));
            }
            $answerKeys = $this->connection->fetchFirstColumn('SELECT dossier_id FROM mission_answer_key WHERE mission_id IN (?)', [$version->missions], [ArrayParameterType::INTEGER]);
            $more = array_diff([...$version->templates, ...$version->duplicates, ...$version->handedOut, ...$version->others, ...array_filter($answerKeys, is_int(...))], $held);
            if ([] === $more) {
                return $version;
            }
            $this->connection->fetchFirstColumn('SELECT id FROM dossier WHERE id IN (?) ORDER BY id FOR UPDATE', [array_values($more)], [ArrayParameterType::INTEGER]);
            $held = [...$held, ...$more];
        }
    }

    private function erase(FormerVersion $version): void
    {
        foreach ($version->distributions as $id) {
            $this->entityManager->clear();
            $distribution = $this->entityManager->find(Distribution::class, $id) ?? throw new \LogicException('Just read.');
            $session = $this->sessions->findOneByDistribution($distribution);
            $refusal = null === $session
                ? $this->distributions->withdraw($distribution, $distribution->getTitle(), $this->actor)
                : $this->examSessions->delete($session, $session->getTitle(), $this->actor);
            if (null !== $refusal) {
                throw new \RuntimeException(\sprintf('Distribution n° %d : %s', $id, $refusal));
            }
        }
        foreach ($version->others as $id) {
            $this->eraser->deleteDossier($this->fresh($id));
        }
        foreach ($version->missions as $id) {
            $this->entityManager->clear();
            $mission = $this->missions->find($id) ?? throw new \LogicException('Just read.');
            if (null !== $mission->getDeliveredAs()) {
                throw new \LogicException(\sprintf('Mission n° %d : une mission livrée ne s’efface pas ici.', $id));
            }
            $this->missionEraser->delete($mission);
        }
        foreach ([...$version->duplicates, ...$version->templates] as $id) {
            $template = $this->fresh($id);
            if ($id === $version->current || $template->getDeliveredAs() === $version->key) {
                throw new \LogicException(\sprintf('Dossier n° %d : une version actuelle ne s’efface pas.', $id));
            }
            $this->templateDeletion->delete($template, $template->getLibraryTitle(), $this->actor);
        }
        $this->entityManager->clear();
    }

    /** The simple title for the present version, when step 12.4 called it « (version corrigée) » and nothing else bears it. */
    private function retitle(FormerVersion $version): ?string
    {
        $current = null === $version->current ? null : $this->fresh($version->current);
        if ($current?->getLibraryTitle() !== $version->title.self::CORRECTED) {
            return null;
        }
        foreach ($this->dossiers->findCommonTemplates() as $other) {
            if ($other->getLibraryTitle() === $version->title) {
                return \sprintf('la version actuelle garde le titre « %s », le modèle n° %d porte déjà le titre simple', $current->getLibraryTitle(), $other->getId());
            }
        }
        $current->describeInLibrary($version->title, $current->getLibraryDescription(), $current->getLibraryLevel(), $current->getLibraryProcesses());
        $this->auditTrail->inDossier($current, AuditAction::TemplateCardChanged, $this->actor, \sprintf('Fiche du modèle « %s » modifiée : l’ancienne version est effacée, il reprend le titre simple', $version->title), ['title' => $version->title]);
        $this->entityManager->flush();

        return 'la version actuelle reprend ce titre';
    }

    /** Deletes the files of the dossiers gone; false when some could not be, which the next run takes up. */
    private function deleteFiles(): bool
    {
        $left = $this->filesLeft();
        try {
            foreach ($left as $id) {
                if (null !== $this->dossiers->find($id)) {
                    throw new \LogicException(\sprintf('Le dossier n° %d existe : ses fichiers restent.', $id));
                }
                $this->eraser->deleteFilesOf($id);
            }

            return true;
        } catch (\Throwable $error) {
            $this->logger->error('Des fichiers de dossiers effacés avec les anciennes versions sont encore dans le stockage ; ils partiront au prochain passage.', ['dossiers' => \count($left), 'exception' => $error]);

            return false;
        }
    }

    /** @return list<int> */
    private function filesLeft(): array
    {
        $report = $this->tasks->find($this->filesTask)?->getReport() ?? '';

        return '' === $report ? [] : array_map(intval(...), explode(' ', $report));
    }

    private function fresh(int $id): Dossier
    {
        $this->entityManager->clear();

        return $this->dossiers->find($id) ?? throw new \LogicException('Just read.');
    }

    private static function counts(FormerVersion $version): string
    {
        return \sprintf('modèle %s ; modèles copiés : %d, distributions : %d, dossiers : %d, missions : %d',
            [] === $version->templates ? 'déjà supprimé' : 'n° '.implode(', ', $version->templates),
            \count($version->duplicates), \count($version->distributions), \count($version->handedOut) + \count($version->others), \count($version->missions));
    }

    private static function report(?string $said, string ...$lines): string
    {
        return mb_strcut(implode("\n", array_filter([$said ?? '', ...$lines], static fn (string $line): bool => '' !== $line)), 0, self::REPORT);
    }
}
