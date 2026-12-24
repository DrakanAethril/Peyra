<?php

declare(strict_types=1);

namespace App\Service\Mission;

use App\Entity\Exam\ExamSession;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletes a mission of the library (step 10.P), the counterpart of DossierEraser for a mission: the teacher's
 * copy its answer key is played in (`DossierEraser::deleteDossier()`, its files with it), then its own row - its
 * answer key and its Sage correspondences with it (their keys cascade). A mission still given lives in its
 * distribution's dossiers: it is refused, its gifts going only with their distribution (`Distributions::withdraw()`,
 * an exam's subject with its exam, `ExamSessions::delete()`).
 *
 * Only the release tasks of steps 10.P and 9D.P call it, and a construction taken back before its chunk `missions`
 * (DossierBuildMissions::undo(), step 10.9): no screen deletes a mission (the user asked for the orphans' deletion
 * alone). It clears the unit of work: entities loaded before are detached afterwards.
 */
final readonly class MissionEraser
{
    public function __construct(private EntityManagerInterface $entityManager, private DossierEraser $eraser, private AnswerKeyStatus $keys)
    {
    }

    /** Why the mission cannot be deleted here, or null. */
    public function refusal(Mission $mission): ?string
    {
        if ($this->count(ExamSession::class, $mission) > 0) {
            return 'sujet d’une épreuve : elle part avec son épreuve';
        }
        $given = $this->count(MissionAssignment::class, $mission);
        if ($given > 0) {
            return \sprintf('encore donnée à %d %s : elle part avec %s', $given, $given > 1 ? 'distributions' : 'distribution', $given > 1 ? 'elles' : 'elle');
        }

        return null;
    }

    public function delete(Mission $mission): void
    {
        $refusal = $this->refusal($mission);
        if (null !== $refusal) {
            throw new \LogicException(\sprintf('Mission n° %d %s.', $mission->getId() ?? 0, $refusal));
        }
        $id = $mission->getId() ?? throw new \LogicException('A saved mission is deleted.');
        $copy = $this->keys->copyOf($mission);
        if (null !== $copy) {
            $this->eraser->deleteDossier($copy);
        }
        // The answer key read above still names its copy, now gone: the unit of work forgets them both.
        $this->entityManager->clear();
        $this->entityManager->remove($this->entityManager->find(Mission::class, $id) ?? throw new \LogicException('The mission is there.'));
        $this->entityManager->flush();
    }

    /** @param class-string<ExamSession|MissionAssignment> $entity */
    private function count(string $entity, Mission $mission): int
    {
        $value = $this->entityManager->createQuery('SELECT COUNT(r.id) FROM '.$entity.' r WHERE r.mission = :mission')->setParameter('mission', $mission)->getSingleScalarResult();

        return \is_int($value) ? $value : (int) (\is_string($value) ? $value : 0);
    }
}
