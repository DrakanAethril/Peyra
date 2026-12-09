<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Construction;

use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Dossier\DossierRestoration;
use App\Entity\Dossier\RestorePoint;
use App\Entity\Identity\User;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\BuildChunkKind;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\RestorationState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Restore\Restorations;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRefused;
use App\Service\Dossier\Restore\RestoreRunner;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Lock\LockFactory;

/**
 * « Revenir avant un morceau » (conception § 17.5.5, step 10.10): while the construction is « en construction », its
 * template goes back to that chunk's step point (Restorations, at once, under the construction's lock), its date with
 * it; that chunk and every installed one after it are marked « revenus » - their documents stay in the construction's
 * history -, the missions they created are deleted with their answer key's copy, their step points too (the template is
 * that state again: the next chunk poses its own). The chunks still installed print their pièces again where the return
 * took them away. The only way to correct a month already assembled; after « Terminer », the teacher corrects in the
 * dossier.
 */
final readonly class DossierBuildRewind
{
    public function __construct(
        private LockFactory $locks,
        private ManagerRegistry $registry,
        private DossierBuildChunkRepository $chunks,
        private Restorations $restorations,
        private RestoreRunner $restoreRunner,
        private RestorePoints $points,
        private DossierBuildMissions $missions,
        private DossierBuildHistory $history,
        private AuditTrail $auditTrail,
    ) {
    }

    /**
     * @return int how many chunks went back
     *
     * @throws DossierBuildRefused
     */
    public function before(DossierBuild $build, int $rank, User $by, ?int $connectionId, \DateTimeImmutable $now): int
    {
        $buildId = (int) $build->getId();
        $lock = $this->locks->createLock(DossierBuildRunner::lockName($buildId), 900.0);
        if (!$lock->acquire()) {
            throw new DossierBuildRefused('La construction est occupée (un morceau s’installe ou s’imprime) : demande le retour dans un moment.', DossierBuilds::BUSY_SECONDS);
        }
        try {
            $build = $this->manager()->find(DossierBuild::class, $buildId) ?? throw new \LogicException('The construction exists.');
            if (DossierBuildState::Building !== $build->getState()) {
                throw new DossierBuildRefused(\sprintf('La construction est « %s » : après « Terminer », on ne revient plus avant un morceau ; corrige dans le dossier.', $build->getState()->label()));
            }
            if (null !== $this->chunks->findInstalling($build)) {
                throw new DossierBuildRefused('Un morceau est en cours d’installation : demande le retour une fois qu’il est installé.', DossierBuilds::BUSY_SECONDS);
            }
            $target = array_find($this->chunks->findByBuild($build), static fn (DossierBuildChunk $chunk): bool => $chunk->getRank() === $rank);
            if (null === $target || DossierBuildChunkState::Installed !== $target->getState()) {
                throw new DossierBuildRefused(\sprintf('Le morceau n° %d n’est pas un morceau installé de la construction : on revient avant un morceau installé.', $rank));
            }
            if (BuildChunkKind::Company === $target->getKind()) {
                throw new DossierBuildRefused('On ne revient pas avant le morceau `societe` : il crée le modèle. Abandonne la construction pour repartir de zéro.');
            }
            $point = $target->getStepPoint();
            if (null === $point || !$point->isReady()) {
                throw new DossierBuildRefused(\sprintf('Le point d’étape du morceau n° %d n’est pas prêt : le retour ne peut pas se faire.', $rank));
            }
            $pointDate = $point->getDossierDate();
            try {
                $restoration = $this->restorations->returnTo($point, false, $by, $now);
            } catch (RestoreRefused $refused) {
                throw new DossierBuildRefused($refused->getMessage());
            }
            $restorationId = (int) $restoration->getId();
            $this->restoreRunner->restore($restorationId, $now);
            if (RestorationState::Done !== $this->manager()->find(DossierRestoration::class, $restorationId)?->getState()) {
                throw new DossierBuildRefused('Le retour au point d’étape n’a pas pu se faire : le modèle est resté tel qu’il était.');
            }

            // The rows of the template are the point's now: what the chunks after it created outside goes too.
            $build = $this->manager()->find(DossierBuild::class, $buildId) ?? throw new \LogicException('The construction outlives its return.');
            $back = array_values(array_filter($this->chunks->findInstalled($build), static fn (DossierBuildChunk $chunk): bool => $chunk->getRank() >= $rank));
            $backIds = array_map(static fn (DossierBuildChunk $chunk): int => (int) $chunk->getId(), $back);
            foreach ($backIds as $chunkId) {
                $this->missions->undo($chunkId); // may clear the unit of work
            }
            $build = $this->manager()->find(DossierBuild::class, $buildId) ?? throw new \LogicException('The construction outlives its return.');
            $pointIds = [];
            foreach ($this->chunks->findByBuild($build) as $chunk) {
                if (\in_array((int) $chunk->getId(), $backIds, true)) {
                    $stepPoint = $chunk->getStepPoint();
                    if (null !== $stepPoint) {
                        $pointIds[] = (int) $stepPoint->getId();
                    }
                    $chunk->markRewound();
                } elseif (DossierBuildChunkState::Installed === $chunk->getState()) {
                    $chunk->requestPrintsAgain($now);
                }
            }
            $by = $this->manager()->find(User::class, $by->getId()) ?? throw new \LogicException('The author outlives the return.'); // the restoration cleared the unit of work
            $template = $build->getTemplate();
            $template->moveDate($pointDate, $now);
            $this->manager()->flush();
            $build->report($this->history->report($build)->toArray());
            $this->auditTrail->inDossier($template, AuditAction::BuildRewound, $by, \sprintf(
                'Construction revenue avant le morceau n° %d (%s) %s : %d %s',
                $rank,
                $target->getKind()->label(),
                null === $connectionId ? 'à l’écran' : 'via Claude, connexion n° '.$connectionId,
                \count($backIds),
                \count($backIds) > 1 ? 'morceaux revenus' : 'morceau revenu',
            ), ['build' => $buildId, 'rank' => $rank, 'connection' => $connectionId]);
            $this->manager()->flush();
            // The return's row holds the point it went to: the points go from a fresh unit of work.
            $this->manager()->clear();
            $by = $this->manager()->find(User::class, $by->getId()) ?? throw new \LogicException('The author outlives the return.');
            foreach ($pointIds as $pointId) {
                $stepPoint = $this->manager()->find(RestorePoint::class, $pointId);
                if (null !== $stepPoint) {
                    $this->points->delete($stepPoint, $by);
                }
            }

            return \count($backIds);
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
