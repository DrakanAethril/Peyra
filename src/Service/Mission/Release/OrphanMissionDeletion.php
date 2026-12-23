<?php

declare(strict_types=1);

namespace App\Service\Mission\Release;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
use App\Entity\Shared\ReleaseTask;
use App\Enum\Dossier\DossierKind;
use App\Service\Mission\AnswerKey\AnswerKeyStatus;
use App\Service\Mission\MissionEraser;
use App\Service\Shared\ReleaseTasks;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The release task of step 10.P (the user's decision of 2026-12-08, answering 9A.P's line of A-VERIFIER): the
 * missions left « sur un dossier modèle supprimé » - those played on the former Menuiserie Vasseur, which the
 * reset of 9A.P kept for want of a door - are deleted with their answer keys (`MissionEraser`). They are played,
 * duplicated and given no more.
 *
 * An orphan is a mission whose template no longer exists (the key was set to null) or is no longer a template;
 * nothing else is ever touched - no other mission, no template, no class. An orphan still given, or the subject of
 * an exam, is kept and named: its gifts belong to its distribution, students' work on them included.
 *
 * Run once, like 9A.P's reset (`ReleaseTasks`): the production entrypoint runs it after the migrations; a run
 * that stopped is taken up by the next, asking afresh which orphans are left.
 */
final readonly class OrphanMissionDeletion
{
    public const string TASK = 'delete-orphan-missions-2026-12';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionEraser $eraser,
        private AnswerKeyStatus $keys,
        private ReleaseTasks $tasks,
    ) {
    }

    public function task(): ?ReleaseTask
    {
        return $this->tasks->find(self::TASK);
    }

    /**
     * The orphans, in the order of their ids, each with what would go and whether it would be kept (`--dry-run`):
     * nothing is written.
     *
     * @return list<OrphanMission>
     */
    public function orphans(): array
    {
        $found = [];
        foreach ($this->orphanIds() as $id) {
            $mission = $this->entityManager->find(Mission::class, $id) ?? throw new \LogicException('Just read.');
            $template = $mission->getTemplate();
            $found[] = new OrphanMission(
                $id,
                $mission->getTitle(),
                $mission->getAuthor()?->getDisplayName() ?? 'bibliothèque commune',
                null === $template ? 'supprimé' : \sprintf('n° %d devenu « %s »', $template->getId() ?? 0, $template->getKind()->label()),
                $this->keys->copyOf($mission)?->getId(),
                $this->keys->isRecorded($mission),
                $this->eraser->refusal($mission),
            );
        }

        return $found;
    }

    /**
     * Deletes the orphans, or takes up a run that stopped; null when it was already done. Answers the orphans it
     * found, deleted or kept (the report kept on the task).
     *
     * @return list<OrphanMission>|null
     */
    public function run(\DateTimeImmutable $now): ?array
    {
        if ($this->task()?->isDone()) {
            return null;
        }
        $taskId = $this->tasks->begin(self::TASK, $now);
        $found = $this->orphans();
        foreach ($found as $orphan) {
            if (null !== $orphan->keptBecause) {
                continue;
            }
            $this->entityManager->clear();
            $mission = $this->entityManager->find(Mission::class, $orphan->id) ?? throw new \LogicException('Just read.');
            // Asked again on the row about to go: a mission whose template is there is never deleted.
            if (!self::isOrphan($mission->getTemplate())) {
                throw new \LogicException(\sprintf('Mission n° %d : son modèle existe.', $orphan->id));
            }
            $this->eraser->delete($mission);
        }
        $this->entityManager->clear();
        $this->tasks->finish($taskId, $now, [] === $found ? 'Aucune mission orpheline.' : implode("\n", array_map(static fn (OrphanMission $orphan): string => $orphan->line(), $found)));

        return $found;
    }

    private static function isOrphan(?Dossier $template): bool
    {
        return null === $template || !$template->isTemplate();
    }

    /** @return list<int> */
    private function orphanIds(): array
    {
        $rows = $this->entityManager->createQuery('SELECT m.id FROM '.Mission::class.' m LEFT JOIN m.template t WHERE t.id IS NULL OR t.kind <> :template ORDER BY m.id')
            ->setParameter('template', DossierKind::Template)
            ->getSingleColumnResult();

        return array_values(array_map(static fn (mixed $id): int => \is_int($id) ? $id : (int) (\is_string($id) ? $id : 0), $rows));
    }
}
