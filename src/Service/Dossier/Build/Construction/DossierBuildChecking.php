<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\DossierBuildState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Build\Check\DossierBuildCheck;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Lock\LockFactory;

/**
 * Runs the automatic check of a construction whose author asked for it (conception § 17.5.6, step 10.10), by
 * app:dossier-build:advance only - a rehearsed closing takes longer than the end of a request -, under the construction's
 * lock, once its pièces are printed: the check (DossierBuildCheck) in its rehearsal, then the result kept on the
 * construction, which goes « À relire » when green, « À corriger » otherwise.
 */
final readonly class DossierBuildChecking
{
    public function __construct(
        private LockFactory $locks,
        private ManagerRegistry $registry,
        private DossierBuildChunkRepository $chunks,
        private DossierBuildCheck $check,
        private AuditTrail $auditTrail,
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
            $result = $this->check->check($build, $now);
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

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();

        return $manager instanceof EntityManagerInterface ? $manager : throw new \LogicException('Doctrine’s manager is an entity manager.');
    }
}
