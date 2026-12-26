<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Dossier\DossierRestoration;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\RestorationState;
use App\Enum\Dossier\RestorePointOrigin;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Restore\Restorations;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRunner;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Installs the chunks of a construction in the background (conception § 17.5.2) - after the answer of the request that
 * gave or looked at it (DossierBuildWorkListener, twelve seconds at most), and by app:dossier-build:advance every minute
 * for what a stopped worker left -, one pass at a time under the construction's lock (LOCK_DSN), one chunk at a time.
 *
 * All or nothing: a chunk's first pass poses its step point (RestorePoint `BuildStep`, outside the limit of ten) and
 * makes its copy; the next one installs the chunk in its author's name (DossierBuildInstaller). A pass that fails takes
 * the template back to that point (Restorations), marks the chunk « en échec » with the error's sentence and logs it at
 * error level - the validator played the doors at blank, so a failure is a fault of Peyra; the missions it created, outside
 * the template, are deleted after that return (DossierBuildMissions::undo()). A pass found begun and never
 * finished (a worker killed) goes back to the point first, and the chunk is installed again from there.
 *
 * With no chunk being installed, a pass prints the pièces an installed chunk asked for (DossierBuildPrinting, step 10.7):
 * the print pass follows the installation and never holds the next chunk back. A template taken back to a step point
 * asks its installed chunks to look at their pièces again.
 */
final readonly class DossierBuildRunner
{
    public const string FAILURE = 'L’installation de ce morceau s’est arrêtée sur une erreur de Peyra : le modèle est revenu à son point d’étape.';

    public const string POINT_FAILED = 'Le point d’étape de ce morceau n’a pas pu être posé : rien n’a été installé.';

    public const string RETURN_FAILED = 'Le retour au point d’étape n’a pas pu être fait : le modèle garde une partie du morceau.';

    public function __construct(
        private LockFactory $locks,
        private ManagerRegistry $registry,
        private Connection $connection,
        private DossierBuildChunkRepository $chunks,
        private DossierBuildInstaller $installer,
        private DossierBuildPrinting $printing,
        private DossierBuildHistory $history,
        private RestorePoints $points,
        private RestoreRunner $restoreRunner,
        private Restorations $restorations,
        private AuditTrail $auditTrail,
        private LoggerInterface $logger,
        private DossierBuildMissions $missions,
    ) {
    }

    public static function lockName(int $buildId): string
    {
        return 'dossier-build-'.$buildId;
    }

    /**
     * One pass; true when it ran and passes are left - callers loop on it, reading the time again before each one,
     * until the chunk is installed or failed, or the construction is held by the other side. After a request's answer
     * ($afterAnswer), a chunk whose pass died is left to app:dossier-build:advance: the death may be the request's own
     * time limit, which the same chunk would meet again at each answer, a return to the point each time (step 10.R1).
     */
    public function pass(int $buildId, \DateTimeImmutable $now, bool $afterAnswer = false): bool
    {
        $lock = $this->locks->createLock(self::lockName($buildId), 600.0);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            $build = $this->manager()->find(DossierBuild::class, $buildId);
            $chunk = null === $build ? null : $this->chunks->findInstalling($build);
            if (null === $build) {
                return false;
            }
            if (null === $chunk) {
                $printing = $this->chunks->findPrinting($build);

                return null !== $printing && $this->print($build, $printing, $now);
            }
            $point = $chunk->getStepPoint();
            if (null === $point) {
                $point = $this->points->create($build->getTemplate(), \sprintf('Avant le morceau n° %d (%s)', $chunk->getRank(), $chunk->getKind()->label()), RestorePointOrigin::BuildStep, $build->getAuthor(), $now);
                $chunk->poseStepPoint($point);
                $this->manager()->flush();
                $this->restoreRunner->preparePoint((int) $point->getId(), $now);

                return true;
            }
            if ($point->isPreparing()) {
                return $this->restoreRunner->preparePoint((int) $point->getId(), $now);
            }
            if (!$point->isReady()) {
                $this->fail((int) $chunk->getId(), self::POINT_FAILED, $now);

                return false;
            }
            if (null !== $chunk->getInstallStartedAt()) {
                // A pass that began writing this chunk died: back to the point, then installed again from there.
                if ($afterAnswer) {
                    return false;
                }
                $chunkId = (int) $chunk->getId();
                $back = $this->back($chunk, $now);
                $chunk = $this->manager()->find(DossierBuildChunk::class, $chunkId) ?? throw new \LogicException('The chunk outlives its return.');
                if (!$back) {
                    $this->fail($chunkId, self::RETURN_FAILED, $now);

                    return false;
                }
                $chunk->restartInstalling();
                $this->manager()->flush();

                return true;
            }

            return $this->install($build, $chunk, $now);
        } finally {
            $lock->release();
        }
    }

    private function install(DossierBuild $build, DossierBuildChunk $chunk, \DateTimeImmutable $now): bool
    {
        $chunk->startInstalling($now);
        $this->manager()->flush();
        $chunkId = (int) $chunk->getId();
        $level = $this->connection->getTransactionNestingLevel();
        try {
            $validation = $this->history->installable($build, $chunk);
            $this->installer->install($build->getTemplate(), $validation->document ?? throw new \LogicException('An installable chunk is read.'), $validation->preview ?? throw new \LogicException('An installable chunk is previewed.'), $build->getAuthor(), $chunk, $now);
            $chunk->markInstalled($now);
            $this->manager()->flush();
            $build->report($this->history->report($build)->toArray());
            $this->auditTrail->inDossier($build->getTemplate(), AuditAction::BuildChunkInstalled, $build->getAuthor(), \sprintf('Morceau n° %d (%s) installé', $chunk->getRank(), $chunk->getKind()->label()), ['build' => $build->getId(), 'rank' => $chunk->getRank()]);
            $this->manager()->flush();

            return $chunk->isPrinting(); // Its pièces next.
        } catch (\Throwable $exception) {
            $this->logger->error('Construction {build}, chunk {rank} not installed: {message}', ['build' => $build->getId(), 'rank' => $chunk->getRank(), 'message' => $exception->getMessage(), 'exception' => $exception]);
            $this->recover($level);
            $chunk = $this->manager()->find(DossierBuildChunk::class, $chunkId) ?? throw new \LogicException('The chunk outlives its failure.');
            $back = $this->back($chunk, $now);
            $sentence = $exception instanceof DossierBuildInstallFailed ? $exception->getMessage().' Le modèle est revenu à son point d’étape.' : self::FAILURE;
            $this->fail($chunkId, $back ? $sentence : self::RETURN_FAILED, $now);
        }

        return false;
    }

    /**
     * Prints a few pièces of the chunk; true when some are left. A failure (Gotenberg away) is logged and left for the
     * next pass: nothing printed is lost, and the chunk stays « à imprimer » - until the tries are spent, when it waits for
     * its author (DossierBuildChunk::notePrintFailure(), step 15.2).
     */
    private function print(DossierBuild $build, DossierBuildChunk $chunk, \DateTimeImmutable $now): bool
    {
        $level = $this->connection->getTransactionNestingLevel();
        try {
            $left = $this->printing->pass($chunk);
            if ($chunk->getPrintFailures() > 0) {
                $chunk->notePrintProgress();
                $this->manager()->flush();
            }

            return $left;
        } catch (\Throwable $exception) {
            $this->logger->error('Construction {build}, chunk {rank}: its pièces were not printed: {message}', ['build' => $build->getId(), 'rank' => $chunk->getRank(), 'message' => $exception->getMessage(), 'exception' => $exception]);
            $this->recover($level);
            $this->notePrintFailure((int) $chunk->getId(), $now);

            return false;
        }
    }

    /** Counts the failed pass on the chunk, so that the page of the construction can say it (step 10.R2). */
    private function notePrintFailure(int $chunkId, \DateTimeImmutable $now): void
    {
        try {
            $chunk = $this->manager()->find(DossierBuildChunk::class, $chunkId);
            $chunk?->notePrintFailure($now);
            $this->manager()->flush();
        } catch (\Throwable $exception) {
            $this->logger->warning('Chunk {chunk}: a print failure could not be noted: {message}', ['chunk' => $chunkId, 'message' => $exception->getMessage()]);
        }
    }

    /** Takes the template back to the chunk's step point; false when the return could not be made. */
    private function back(DossierBuildChunk $chunk, \DateTimeImmutable $now): bool
    {
        $point = $chunk->getStepPoint() ?? throw new \LogicException('A chunk being installed has its step point.');
        $chunkId = (int) $chunk->getId();
        try {
            $restoration = $this->restorations->returnTo($point, false, $chunk->getBuild()->getAuthor(), $now);
        } catch (\Throwable $exception) {
            $this->logger->error('Construction {build}: no return to the step point of chunk {rank}: {message}', ['build' => $chunk->getBuild()->getId(), 'rank' => $chunk->getRank(), 'message' => $exception->getMessage(), 'exception' => $exception]);

            return false;
        }
        $restorationId = (int) $restoration->getId();
        $buildId = (int) $chunk->getBuild()->getId();
        $this->restoreRunner->restore($restorationId, $now);
        $done = $this->manager()->find(DossierRestoration::class, $restorationId);
        if (RestorationState::Done !== $done?->getState()) {
            return false;
        }
        // The missions the chunk created live outside the template: deleted with their answer key's copy.
        $this->missions->undo($chunkId);
        $build = $this->manager()->find(DossierBuild::class, $buildId) ?? throw new \LogicException('The construction outlives its return.');
        foreach ($this->chunks->findInstalled($build) as $installed) {
            $installed->requestPrintsAgain($now);
        }
        $this->manager()->flush();

        return true;
    }

    private function fail(int $chunkId, string $sentence, \DateTimeImmutable $now): void
    {
        $chunk = $this->manager()->find(DossierBuildChunk::class, $chunkId) ?? throw new \LogicException('A failed chunk is kept.');
        $chunk->markFailed($sentence, $now);
        $build = $chunk->getBuild();
        $this->auditTrail->inDossier($build->getTemplate(), AuditAction::BuildChunkFailed, 'Peyra', \sprintf('Morceau n° %d (%s) en échec : %s', $chunk->getRank(), $chunk->getKind()->label(), $sentence), ['build' => $build->getId(), 'rank' => $chunk->getRank()]);
        $this->manager()->flush();
    }

    /** What the failed pass left: its transactions rolled back down to where the pass began, the manager reopened or cleared. */
    private function recover(int $level): void
    {
        while ($this->connection->getTransactionNestingLevel() > $level) {
            $this->connection->rollBack();
        }
        if ($this->manager()->isOpen()) {
            $this->manager()->clear();
        } else {
            $this->registry->resetManager();
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('Doctrine’s manager is an entity manager.');
    }
}
