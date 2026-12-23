<?php

declare(strict_types=1);

namespace App\Service\Mission\Preparation;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionPreparation;
use App\Enum\Dossier\DistributionCopyState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes which dossiers wait for a mission's prelude (step 12.4), in the transaction that makes them: the gift, for the
 * dossiers already made; the copy, for one made after the gift. So a dossier is never open to its student between the two.
 * The caller flushes; MissionPreparations does the work.
 */
final readonly class MissionPreparationBook
{
    public function __construct(private EntityManagerInterface $entityManager, private DistributionCopyRepository $copies, private MissionAssignmentRepository $assignments)
    {
    }

    /** Why the mission cannot begin in the distribution's dossiers, null when it can: a date never goes back for it. */
    public function refusal(Mission $mission, Distribution $distribution): ?string
    {
        $date = MissionPrelude::of($mission)?->date;
        if (null === $date) {
            return null;
        }
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            $reached = $copy->getDossier()?->getDossierDate();
            if (null !== $reached && $reached->format('Y-m-d') > $date->format('Y-m-d')) {
                return \sprintf('Des dossiers de cette distribution sont déjà au %s ; cette mission commence au %s. Donnez-la à une nouvelle distribution du modèle.', $reached->format('d/m/Y'), $date->format('d/m/Y'));
            }
        }

        return null;
    }

    /** The ready dossiers of the mission just given; answers how many wait. */
    public function atTheGift(MissionAssignment $assignment, \DateTimeImmutable $now): int
    {
        if (true !== MissionPrelude::of($assignment->getMission())?->changesTheDossier()) {
            return 0;
        }
        $count = 0;
        foreach ($this->copies->findByDistribution($assignment->getDistribution()) as $copy) {
            $dossier = $copy->getDossier();
            if (null !== $dossier && DistributionCopyState::Ready === $copy->getState()) {
                $this->entityManager->persist(new MissionPreparation($assignment, $dossier, $now));
                ++$count;
            }
        }

        return $count;
    }

    /** A dossier just copied, whose distribution was given its missions before. */
    public function atTheCopy(DistributionCopy $copy, Dossier $dossier, \DateTimeImmutable $now): void
    {
        foreach (array_reverse($this->assignments->findBy(['distribution' => $copy->getDistribution()], ['givenAt' => 'DESC', 'id' => 'DESC'])) as $assignment) {
            if (true === MissionPrelude::of($assignment->getMission())?->changesTheDossier()) {
                $this->entityManager->persist(new MissionPreparation($assignment, $dossier, $now));
            }
        }
    }
}
