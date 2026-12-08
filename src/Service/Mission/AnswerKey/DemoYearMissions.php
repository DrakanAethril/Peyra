<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Demo\DemoYearMissionFile;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The two missions of lot 3 given to the distribution of the year's template in development (review 3.9,
 * the source's `year_missions`): « TVA du mois », then « Travaux d'inventaire et clôture » - the
 * latest given being the one its dossiers play. Each is created in the name of the distribution's author
 * through the mission's own door, its answer key played in the answer key's copy by the gestures the file
 * names (AnswerGestures) and recorded, then given; its first students play their gestures the same way, tick
 * the declared tasks and hand in. Beside AnswerKeys because it plays
 * answer keys (AnswerKeyStaysHomeTest); called by app:dev:dossiers only.
 *
 * @phpstan-import-type DemoYearMission from DemoYearMissionFile
 */
final readonly class DemoYearMissions
{
    /** The part of the demonstration's source the missions are read from. */
    private const string PART = 'year_missions';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionRepository $missions,
        private MissionSheet $sheet,
        private AnswerKeys $answerKeys,
        private AnswerKeyStatus $status,
        private MissionAssignments $assignments,
        private MissionAssignmentRepository $assignmentRepository,
        private DistributionCopyRepository $copies,
        private DossierContext $context,
        private StudentMissions $studentMissions,
        private MissionProgressRepository $progresses,
        private MissionPlay $play,
        private RestoreRunner $restoreRunner,
        private CurrentMission $currentMission,
        private AnswerGestures $gestures,
        private DossierSource $source,
    ) {
    }

    /**
     * Gives each mission of the file to the distribution, in order (one already given is skipped);
     * `$played` asks for its students' plays. Answers the missions.
     *
     * @return list<Mission>
     */
    public function give(Distribution $distribution, bool $played, \DateTimeImmutable $now): array
    {
        $teacher = $distribution->getAuthor() ?? throw new \LogicException('A distribution of the demonstration has its author.');
        $template = $distribution->getTemplate() ?? throw new \LogicException('The distribution keeps its template.');
        $dossiers = [];
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            if (null !== $copy->getDossier() && null !== $copy->getStudent()) {
                $dossiers[] = [$copy->getDossier(), $copy->getStudent()];
            }
        }
        usort($dossiers, static fn (array $a, array $b): int => strcmp($a[1]->getSortName(), $b[1]->getSortName()));

        $given = [];
        $rows = $this->file()->missions;
        foreach ($rows as $index => $row) {
            $mission = $this->missionOf($template, $teacher, $row, $now);
            $given[] = $mission;
            if (null !== $this->assignmentRepository->findOneFor($mission, $distribution)) {
                continue;
            }
            $assignment = $this->assignments->give($mission, $distribution, $now->modify('+'.$row['dueDays'].' days'), $teacher, $now);
            $this->currentMission->reset();
            // Only the latest mission given is played by the dossiers: the plays are the last one's.
            foreach ($played && $index === \count($rows) - 1 ? $row['plays'] : [] as $play) {
                if (!isset($dossiers[$play['rank']])) {
                    continue;
                }
                [$dossier, $student] = $dossiers[$play['rank']];
                $this->context->within($dossier, function () use ($dossier, $student, $play, $mission, $row, $now): void {
                    $this->gestures->play($dossier, $play['gestures'], $student, $now, $this->source->origin(self::PART));
                    $keys = self::keys($mission, $row);
                    foreach ($play['declare'] as $key) {
                        $this->studentMissions->declare($dossier, $keys[$key], true, $student);
                    }
                    $this->entityManager->flush();
                });
                $progress = $this->progresses->findOneFor($assignment, $dossier);
                $tasks = $this->context->within($dossier, fn (): array => $this->play->tasks($assignment, $dossier, $progress));
                $this->studentMissions->noteActivity($assignment, $dossier, \count(array_filter($tasks, static fn (array $task): bool => $task['done'])), $now->modify('-'.(20 * ($play['rank'] + 1)).' minutes'));
                if ($play['submit']) {
                    $point = $this->studentMissions->submit($dossier, $student, $now);
                    $this->restoreRunner->preparePoint((int) $point->getId(), $now);
                }
            }
        }

        return $given;
    }

    private function file(): DemoYearMissionFile
    {
        return DemoYearMissionFile::fromArray($this->source->part(self::PART), $this->source->origin(self::PART));
    }

    /** Whether the distribution plays the file's missions already. */
    public function isGiven(Distribution $distribution): bool
    {
        $titles = array_map(static fn (array $row): string => $row['title'], $this->file()->missions);
        foreach ($this->assignmentRepository->findBy(['distribution' => $distribution]) as $assignment) {
            if (\in_array($assignment->getMission()->getTitle(), $titles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The teacher's mission of that title on the template, created, its answer key played and recorded.
     *
     * @param DemoYearMission $row
     */
    private function missionOf(Dossier $template, User $teacher, array $row, \DateTimeImmutable $now): Mission
    {
        foreach ($this->missions->findByAuthor($teacher) as $mission) {
            if ($mission->getTitle() === $row['title'] && $mission->getTemplate() === $template && $this->status->isRecorded($mission)) {
                return $mission;
            }
        }
        $mission = $this->sheet->create($template, $row['title'], $teacher, $now);
        $this->sheet->describe($mission, $row['title'], $row['statement'], array_map(static fn ($module): string => $module->value, $row['modules']), $teacher);
        $this->sheet->setTasks($mission, $row['tasks'], $teacher);
        $this->sheet->aimAt($mission, $row['activities'], $teacher);
        $this->sheet->settle($mission, $row['level'], $row['behaviour'], false, $teacher);
        $copy = $this->answerKeys->play($mission, $teacher, $now);
        $this->context->within($copy, fn () => $this->gestures->play($copy, $row['answer'], $teacher, $now, $this->source->origin(self::PART)));
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /**
     * The file's task keys turned into the mission's (MissionSheet gives each task a key of its own; the
     * file's are read by the tasks' order).
     *
     * @param DemoYearMission $row
     *
     * @return array<string, string>
     */
    private static function keys(Mission $mission, array $row): array
    {
        $keys = [];
        foreach ($mission->getTasks() as $rank => $task) {
            $keys[$row['tasks'][$rank]['key'] ?? ''] = $task['key'];
        }

        return $keys;
    }
}
