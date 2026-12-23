<?php

declare(strict_types=1);

namespace App\Service\Mission;

use App\Command\Mission\PrepareMissionsCommand;
use App\Entity\Dossier\Distribution;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Audit\AuditAction;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Service\Audit\AuditTrail;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Mission\AnswerKey\MissionSetups;
use App\Service\Mission\Correction\MissionStarts;
use App\Service\Mission\Preparation\MissionPrelude;
use App\Service\Mission\Preparation\MissionPreparationBook;
use App\Service\Shared\Background\BackgroundCommands;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * « Donner la mission » (step 2.9a; design-ux.md § 4.2): a mission given to a distribution of its
 * template, due back at a real date after now - from then on its settings are the distribution's
 * dossiers' (CurrentMission). Once per distribution; a later mission given to it takes over. Each
 * ready dossier keeps where it stood (MissionStarts), what its correction compares from.
 *
 * A mission written in `peyra-dossier/1` (step 10.16a) first carries the distribution's dossiers to its date and plays
 * its `setup` in each (MissionSetups), in one transaction with the gift: its answer key starts from that state, so do
 * the students. Refused while a dossier of the distribution is still being copied, and - for a mission created through
 * the connector, or built by a construction not yet published - until its answer key is played and reviewed (step 10.16b).
 *
 * A mission with a prelude (MissionPrelude, step 12.4) is given at once and its dossiers are prepared in the background,
 * closed until they are ready: months of payroll take seconds in each. It takes dossiers that have not gone past it.
 */
final readonly class MissionAssignments
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionAssignmentRepository $assignments,
        private AuditTrail $auditTrail,
        private CurrentMission $current,
        private MissionStarts $starts,
        private ExamSessionRepository $exams,
        private MissionSetups $setups,
        private AnswerKeyStatus $keyStatus,
        private Connection $connection,
        private MissionPreparationBook $preparations,
        private MissionPreparationRepository $pending,
        private BackgroundCommands $background,
    ) {
    }

    /**
     * What stops the gift, by field (`distribution`, `dueAt`, `review`); empty when it may be made. The connector's récapitulatif
     * reads it too.
     *
     * @return array<string, string>
     */
    public function refusals(Mission $mission, ?Distribution $distribution, ?\DateTimeImmutable $dueAt, \DateTimeImmutable $now): array
    {
        $errors = [];
        if (null === $distribution) {
            $errors['distribution'] = 'Choisissez la distribution à qui donner la mission.';
        } elseif (null === $mission->getTemplate() || $distribution->getTemplate() !== $mission->getTemplate()) {
            $errors['distribution'] = 'Cette distribution n’a pas été faite depuis le dossier modèle de la mission.';
        } elseif (null !== $this->exams->findOneByDistribution($distribution)) {
            // An exam's distribution plays its subject and nothing else (lot 6, step 6.1a).
            $errors['distribution'] = 'Cette distribution est celle d’une épreuve.';
        } elseif (null !== $this->assignments->findOneFor($mission, $distribution)) {
            $errors['distribution'] = 'La mission est déjà donnée à cette distribution.';
        } elseif (null !== $refusal = $this->setups->refusal($mission, $distribution)) {
            $errors['distribution'] = $refusal;
        } elseif ($this->pending->hasPendingIn($distribution)) {
            $errors['distribution'] = 'Les dossiers de cette distribution sont en préparation pour une autre mission : réessayez dans un instant.';
        } elseif (null !== $refusal = $this->preparations->refusal($mission, $distribution)) {
            $errors['distribution'] = $refusal;
        }
        // An answer key Claude's gestures recorded is given once its author read it again (step 10.16b).
        $review = $this->keyStatus->giftRefusal($mission);
        if (null !== $review) {
            $errors['review'] = $review;
        }
        if (null === $dueAt) {
            $errors['dueAt'] = 'Indiquez la date de rendu.';
        } elseif ($dueAt <= $now) {
            $errors['dueAt'] = 'La date de rendu est à venir.';
        }

        return $errors;
    }

    /** @param string $via how the gift came, for the audit trail (« via Claude, connexion n° 12 »); empty at the screen */
    public function give(Mission $mission, ?Distribution $distribution, ?\DateTimeImmutable $dueAt, User $actor, \DateTimeImmutable $now, string $via = ''): MissionAssignment
    {
        $errors = $this->refusals($mission, $distribution, $dueAt, $now);
        if ([] !== $errors || null === $distribution || null === $dueAt) {
            throw MissionRefused::of($errors);
        }
        if (null === $mission->getBuilt()) {
            // One transaction: the gift first, then the dossiers it finds made (MissionPreparationBook).
            $assignment = $this->connection->transactional(fn (): MissionAssignment => $this->record($mission, $distribution, $dueAt, $actor, $now, $via));
            if ($this->pending->hasPendingIn($distribution)) {
                $this->background->start(PrepareMissionsCommand::NAME);
            }

            return $assignment;
        }
        // Not wrapInTransaction(): it closes the entity manager on a refusal, and the screen draws the form again.
        $this->connection->beginTransaction();
        try {
            $this->setups->play($mission, $distribution, $actor, $now);
            $assignment = $this->record($mission, $distribution, $dueAt, $actor, $now, $via);
            $this->connection->commit();

            return $assignment;
        } catch (\Throwable $failure) {
            $this->connection->rollBack();
            // What the manager holds was written by the rolled back transaction: no later flush may write it again.
            $this->entityManager->clear();
            $this->current->reset();

            throw $failure;
        }
    }

    private function record(Mission $mission, Distribution $distribution, \DateTimeImmutable $dueAt, User $actor, \DateTimeImmutable $now, string $via): MissionAssignment
    {
        $assignment = new MissionAssignment($mission, $distribution, $actor, $now, $dueAt);
        $this->entityManager->persist($assignment);
        if (true === MissionPrelude::of($mission)?->changesTheDossier()) {
            $this->entityManager->flush();
            $this->preparations->atTheGift($assignment, $now);
        } else {
            $this->starts->take($assignment, $now);
        }
        $this->auditTrail->record(AuditAction::MissionGiven, $actor, 'mission', (string) $mission->getId(), \sprintf(
            'Mission « %s » donnée à « %s » (%s), à rendre le %s%s',
            $mission->getTitle(),
            $distribution->getTitle(),
            $distribution->getSchoolClass()->getName(),
            $dueAt->format('d/m/Y H:i'),
            '' === $via ? '' : ', '.$via,
        ), ['distribution' => $distribution->getId()]);
        $this->entityManager->flush();
        $this->current->reset();

        return $assignment;
    }
}
