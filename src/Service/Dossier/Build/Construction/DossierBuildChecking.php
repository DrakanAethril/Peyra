<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierBuildState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Build\Check\BuildCheckLine;
use App\Service\Dossier\Build\Check\BuildCheckResult;
use App\Service\Dossier\Build\Check\DossierBuildCheck;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Runs the automatic check of a construction whose author asked for it (conception § 17.5.6, step 10.10), by
 * app:dossier-build:advance only - a rehearsed closing takes longer than the end of a request -, under the construction's
 * lock, once its pièces are printed: the check (DossierBuildCheck) in its rehearsal, then the result kept on the
 * construction, which goes « À relire » when green, « À corriger » otherwise. A check that stops on an error of Peyra's
 * - the rehearsal's transaction escaped, a fact unreadable - is kept as one red line and logged: the construction goes
 * « À corriger » rather than stay « Contrôle en cours », run again every minute (step 10.R1). Pièces Peyra stopped trying to
 * print (step 15.2) are named on a line that stays green: nothing the author corrects in the dossier would print them.
 */
final readonly class DossierBuildChecking
{
    public function __construct(
        private LockFactory $locks,
        private ManagerRegistry $registry,
        private DossierBuildChunkRepository $chunks,
        private DossierBuildCheck $check,
        private DossierBuildPrinting $printing,
        private AuditTrail $auditTrail,
        private LoggerInterface $logger,
    ) {
    }

    /** True when the check ran; false when the construction is not waiting for one, is held, or still prints. */
    public function run(int $buildId, \DateTimeImmutable $now): bool
    {
        $lock = $this->locks->createLock(DossierBuildRunner::lockName($buildId), 900.0);
        if (!$lock->acquire()) {
            return false;
        }
        try {
            $build = $this->manager()->find(DossierBuild::class, $buildId);
            if (null === $build || DossierBuildState::Checking !== $build->getState() || null !== $this->chunks->findPrinting($build) || null !== $this->chunks->findInstalling($build)) {
                return false;
            }
            $level = $this->manager()->getConnection()->getTransactionNestingLevel();
            try {
                $unprinted = $this->unprinted($build);
                $result = $this->check->check($build, $now);
                if (null !== $unprinted) {
                    $result = new BuildCheckResult([...$result->lines, $unprinted], $result->checkedAt);
                }
            } catch (\Throwable $exception) {
                $this->logger->error('Construction {build}: the automatic check stopped: {message}', ['build' => $buildId, 'message' => $exception->getMessage(), 'exception' => $exception]);
                $this->recover($level);
                $result = self::stopped($exception, $now);
            }
            $build = $this->manager()->find(DossierBuild::class, $buildId) ?? throw new \LogicException('The construction outlives its check.');
            $build->checked($result->toArray(), $result->isGreen());
            $red = \count(array_filter($result->lines, static fn ($line): bool => !$line->isGreen()));
            $this->auditTrail->inDossier($build->getTemplate(), AuditAction::BuildChecked, 'Peyra', $result->isGreen() ? 'Contrôle automatique vert : la construction est à relire' : \sprintf('Contrôle automatique : %d %s à corriger', $red, $red > 1 ? 'lignes' : 'ligne'), ['build' => $buildId, 'green' => $result->isGreen()]);
            $this->manager()->flush();

            return true;
        } finally {
            $lock->release();
        }
    }

    /** The check that stopped, as the one red line the author reads: whatever they correct, « Relancer » runs it again. */
    public static function stopped(\Throwable $exception, \DateTimeImmutable $now): BuildCheckResult
    {
        return new BuildCheckResult([new BuildCheckLine('CHECK', 'Contrôle automatique', ['Le contrôle s’est arrêté sur une erreur de Peyra : '.$exception->getMessage()], 'Relancez le contrôle ; si l’erreur revient, signalez-la.')], $now);
    }

    private function unprinted(DossierBuild $build): ?BuildCheckLine
    {
        $numbers = [];
        foreach ($this->chunks->findInstalled($build) as $chunk) {
            if ($chunk->isPrintStopped()) {
                $numbers = [...$numbers, ...$this->printing->waiting($chunk)];
            }
        }
        if ([] === $numbers) {
            return null;
        }
        $more = \count($numbers) - 5;

        return new BuildCheckLine('PIECES', 'Pièces', [], \sprintf('%d %s, leurs écritures sont là : %s%s. « Réessayer l’impression » avant de publier.', \count($numbers), 1 === \count($numbers) ? 'pièce non imprimée' : 'pièces non imprimées', implode(', ', \array_slice($numbers, 0, 5)), $more > 0 ? \sprintf(' et %d autres', $more) : ''));
    }

    private function recover(int $level): void
    {
        $connection = $this->manager()->getConnection();
        while ($connection->getTransactionNestingLevel() > $level) {
            $connection->rollBack();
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
