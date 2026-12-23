<?php

declare(strict_types=1);

namespace App\Service\Mission\Preparation;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionPreparation;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\RestorePointOrigin;
use App\Enum\Mission\MissionPreparationState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DossierRestorationRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Accounting\Closing\ClosingRefused;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\Distribution\DistributionLive;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Exam\ExamRefused;
use App\Service\Mission\Correction\MissionStarts;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionRefused;
use App\Service\Shared\Background\TransactionRetry;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;

/**
 * Brings one dossier to where its mission begins (step 12.4), in the background (`app:mission:prepare`): its date moved,
 * the months before played, a restore point « Départ de la mission » - what the teacher's reset goes back to from then
 * on - and the mission's start (MissionStarts), **in one transaction**: a dossier is ready whole, or it is what it was.
 * A process stopped in the middle leaves the row pending and the dossier untouched; the next pass does it from nothing.
 *
 * It holds the lock of the dossier's copy (Distributions::withdraw() then refuses) and the one of its restore work. A
 * failure is said on the row with its reason, in the trail and at error level in the log; « Relancer » asks again.
 */
final readonly class MissionPreparations
{
    public const string START_POINT = 'Départ de la mission';

    private const string FAILURE = 'La préparation s’est arrêtée sur une erreur. Relancez-la ; si elle échoue encore, prévenez l’administrateur.';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Connection $connection,
        private TransactionRetry $retry,
        private LockFactory $locks,
        private MissionPreparationRepository $preparations,
        private DistributionCopyRepository $copies,
        private DossierRestorationRepository $restorations,
        private MissionAssignmentRepository $assignments,
        private MissionPreludes $preludes,
        private MissionStarts $starts,
        private RestorePoints $points,
        private DossierEraser $eraser,
        private CurrentMission $current,
        private AuditTrail $auditTrail,
        private DistributionLive $live,
        private LoggerInterface $logger,
    ) {
    }

    /** Prepares one dossier; false when there was nothing to do here (done, or held by somebody else: left waiting). */
    public function prepare(int $id, \DateTimeImmutable $now): bool
    {
        $preparation = $this->preparations->find($id);
        if (null === $preparation || !$preparation->getState()->isPending()) {
            return false;
        }
        $held = $this->hold($preparation->getDossier());
        if (null === $held) {
            return false;
        }
        try {
            $this->entityManager->refresh($preparation);
            if (!$preparation->getState()->isPending() || null !== $this->restorations->findRunning($preparation->getDossier())) {
                return false;
            }
            $preparation->markPreparing();
            $this->entityManager->flush();
            try {
                $this->retry->run(fn () => $this->bring($id, $now));
            } catch (\Throwable $exception) {
                $this->retry->recover();
                $this->fail($id, $exception, $now);
            }
            $this->current->reset();
            $distribution = $this->preparations->find($id)?->getAssignment()->getDistribution();
            if (null !== $distribution) {
                $this->live->announce($distribution);
            }

            return true;
        } finally {
            foreach ($held as $lock) {
                $lock->release();
            }
        }
    }

    /** Whether « Relancer » is offered: it failed, and no later mission was given to the same dossiers since. */
    public function mayRetry(MissionPreparation $preparation): bool
    {
        $assignment = $preparation->getAssignment();

        return MissionPreparationState::Failed === $preparation->getState()
            && $assignment === $this->assignments->findOneBy(['distribution' => $assignment->getDistribution()], ['givenAt' => 'DESC', 'id' => 'DESC']);
    }

    /** « Relancer »: it waits again (the caller flushes, then starts the preparation). */
    public function retry(MissionPreparation $preparation, User $by): void
    {
        if (!$this->mayRetry($preparation)) {
            throw MissionRefused::of(['preparation' => 'Seule la préparation en échec de la dernière mission donnée se relance.']);
        }
        $preparation->retry();
        $this->auditTrail->inDossier($preparation->getDossier(), AuditAction::MissionPreparationRetried, $by, \sprintf('Préparation du dossier pour la mission « %s » relancée', $preparation->getAssignment()->getMission()->getTitle()));
    }

    private function bring(int $id, \DateTimeImmutable $now): void
    {
        $preparation = $this->preparations->find($id) ?? throw new \LogicException('A preparation held.');
        $assignment = $preparation->getAssignment();
        $dossier = $preparation->getDossier();
        $prelude = MissionPrelude::of($assignment->getMission()) ?? throw new \LogicException('A mission with a prelude.');
        $snapshotId = null;
        // Not wrapInTransaction(): it closes the entity manager on a refusal.
        $this->connection->beginTransaction();
        try {
            if (null !== $prelude->date && $dossier->getDossierDate()->format('Y-m-d') > $prelude->date->format('Y-m-d')) {
                throw MissionRefused::of(['preparation' => \sprintf('Le dossier est au %s : la mission commence au %s.', $dossier->getDossierDate()->format('d/m/Y'), $prelude->date->format('d/m/Y'))]);
            }
            $by = $assignment->getGivenBy();
            $this->preludes->play($dossier, $prelude, $by, $now);
            $this->starts->takeOf($assignment, $dossier, $now);
            $this->auditTrail->inDossier($dossier, AuditAction::MissionPrepared, $by, \sprintf('Dossier préparé pour la mission « %s »', $assignment->getMission()->getTitle()));
            $point = $this->points->create($dossier, self::START_POINT, RestorePointOrigin::Start, $by, $now);
            $this->entityManager->flush();
            $snapshotId = $point->getSnapshot()->getId();
            $this->points->prepare($point, $now);
            $preparation->markReady($now);
            $this->entityManager->flush();
            $this->connection->commit();
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                try {
                    $this->connection->rollBack();
                } catch (\Throwable) {
                    // A deadlock's victim: TransactionRetry closes the connection.
                }
            }
            if (null !== $snapshotId) {
                $this->eraser->deleteFilesOf($snapshotId);
            }
            throw $exception;
        }
    }

    private function fail(int $id, \Throwable $exception, \DateTimeImmutable $now): void
    {
        $preparation = $this->preparations->find($id);
        if (null === $preparation) {
            return;
        }
        $this->logger->error('Mission preparation {preparation} not made: {message}', ['preparation' => $id, 'message' => $exception->getMessage(), 'exception' => $exception]);
        $reason = $exception instanceof \InvalidArgumentException || $exception instanceof MissionRefused || $exception instanceof ClosingRefused || $exception instanceof ExamRefused ? $exception->getMessage() : self::FAILURE;
        $preparation->markFailed($reason, $now);
        $this->auditTrail->inDossier($preparation->getDossier(), AuditAction::MissionPreparationFailed, 'Peyra', \sprintf('Dossier non préparé pour la mission « %s » : %s Il n’a pas changé.', $preparation->getAssignment()->getMission()->getTitle(), $reason));
        $this->entityManager->flush();
    }

    /** @return list<SharedLockInterface>|null null when somebody else holds the dossier */
    private function hold(Dossier $dossier): ?array
    {
        $names = [RestoreRunner::lockName((int) $dossier->getId())];
        $copy = $this->copies->findOneBy(['dossier' => $dossier]);
        if (null !== $copy) {
            $names[] = Distributions::lockName((int) $copy->getId());
        }
        $held = [];
        foreach ($names as $name) {
            $lock = $this->locks->createLock($name, 600.0);
            if (!$lock->acquire()) {
                foreach ($held as $one) {
                    $one->release();
                }

                return null;
            }
            $held[] = $lock;
        }

        return $held;
    }
}
