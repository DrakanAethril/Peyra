<?php

declare(strict_types=1);

namespace App\Service\Shared\Assistance;

use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Identity\AdministrationAction;
use App\Service\Identity\AdministrationJournal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door to a student's aménagements (Fiche étudiant › Aménagements): their own assistance
 * level, set or given back to the mission's, and their extra time for an exam (step 6.1a), each change
 * in the administration journal. It takes effect at the student's next screen.
 */
final readonly class StudentAssistance
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AdministrationJournal $journal,
    ) {
    }

    /** False when the level was already that one (nothing is written). */
    public function set(User $student, ?AssistanceLevel $level, User $by, \DateTimeImmutable $at): bool
    {
        if ($student->getAssistanceLevel() === $level) {
            return false;
        }
        $before = $student->getAssistanceLevel();
        $student->setAssistanceLevel($level);
        $this->journal->recordStudent($at, $by, AdministrationAction::StudentAssistanceChanged, $student, \sprintf('%s → %s', self::label($before), self::label($level)));
        $this->entityManager->flush();

        return true;
    }

    /**
     * The student's extra time for an exam, in percent (lot 6, step 6.1a), null or 0 for none: proposed
     * at an exam's preparation. False when it was already that one (nothing is written).
     */
    public function setExtraTime(User $student, ?int $percent, User $by, \DateTimeImmutable $at): bool
    {
        $percent = 0 === $percent ? null : $percent;
        if ($student->getExtraTimePercent() === $percent) {
            return false;
        }
        $before = $student->getExtraTimePercent();
        $student->setExtraTimePercent($percent);
        $this->journal->recordStudent($at, $by, AdministrationAction::StudentExtraTimeChanged, $student, \sprintf('%s → %s', self::extraTimeLabel($before), self::extraTimeLabel($percent)));
        $this->entityManager->flush();

        return true;
    }

    /** « + 33 % », or « Aucun » for none. */
    public static function extraTimeLabel(?int $percent): string
    {
        return null === $percent || 0 === $percent ? 'Aucun' : '+ '.$percent.' %';
    }

    /** « Contrôles bloquants », or « Celui de la mission » for none. */
    public static function label(?AssistanceLevel $level): string
    {
        return $level?->label() ?? 'Celui de la mission';
    }
}
