<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Dossier\Demo\DemoCostStudies;
use App\Service\Dossier\Demo\DemoSecondYearMissionFile;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Mission\Preparation\MissionPrelude;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The two missions of lot 5 given to the second-year class's distribution in development (review
 * 5.8, `fixtures/demo/second_year_missions.yaml`): « Requêtes SQL sur le dossier », then « Coût de
 * revient et seuil de rentabilité » - the latest given being the one its dossiers play. Each is
 * created in the name of the distribution's author through the mission's own door, its answer key
 * played in the answer key's copy (the cost study written there, the queries joined to their tasks
 * with the result the server computes for a teacher) and recorded, then given; its first students
 * play it as the file says, through the doors a student's screens use - a study saved, queries
 * saved with the result their browser would have printed (computed here, development only, as
 * DemoInstaller does for the demonstration's queries), tasks ticked, handed in. Beside AnswerKeys
 * because it plays answer keys (AnswerKeyStaysHomeTest); called by app:dev:dossiers only.
 *
 * @phpstan-import-type DemoSecondYearMission from DemoSecondYearMissionFile
 * @phpstan-import-type DemoPlay from DemoSecondYearMissionFile
 */
final readonly class DemoSecondYearMissions
{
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
        private DemoCostStudies $costStudies,
        private SqlQueries $sqlQueries,
        private SqlDatabaseFile $databases,
        private StudentMissions $studentMissions,
        private MissionProgressRepository $progresses,
        private MissionPlay $play,
        private RestoreRunner $restoreRunner,
        private CurrentMission $currentMission,
        private AnswerGestures $gestures,
        private DossierSource $source,
    ) {
    }

    /** The same door on another source's `second_year_missions` (a case of `fixtures/cases/`, step 9B.9). */
    public function from(DossierSource $source): self
    {
        return clone($this, ['source' => $source]);
    }

    /** The source's file, its `second_year_missions`. */
    public function file(): DemoSecondYearMissionFile
    {
        return DemoSecondYearMissionFile::fromArray($this->source->part('second_year_missions'), $this->source->origin('second_year_missions'));
    }

    /**
     * Gives each mission of the file to the distribution, in order (one already given is skipped);
     * `$played` asks for its students' plays; `$only` keeps the one mission of that title (a case's missions each have
     * their own distribution). A mission's `setup` is played in the answer key's copy and in every dossier before it is
     * given, as DemoYearMissions does. Answers the missions.
     *
     * @return list<Mission>
     */
    public function give(Distribution $distribution, bool $played, \DateTimeImmutable $now, ?string $only = null): array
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
        foreach ($this->file()->missions as $index => $row) {
            if (null !== $only && $row['title'] !== $only) {
                continue;
            }
            $mission = $this->missionOf($template, $teacher, $row, $index, $now);
            $given[] = $mission;
            if (null !== $this->assignmentRepository->findOneFor($mission, $distribution)) {
                continue;
            }
            // The setup and the mission given in one transaction (review 9A.R1): a setup is no idempotent gesture.
            $assignment = $this->entityManager->wrapInTransaction(function () use ($distribution, $mission, $row, $dossiers, $teacher, $now): MissionAssignment {
                foreach ([] === $row['setup'] ? [] : $dossiers as [$dossier]) {
                    $this->context->within($dossier, function () use ($dossier, $row, $teacher, $now): void {
                        $this->gestures->play($dossier, $row['setup'], $teacher, $now, $this->source->origin('second_year_missions'));
                        $this->entityManager->flush();
                    });
                }

                return $this->assignments->give($mission, $distribution, $now->modify('+'.$row['dueDays'].' days'), $teacher, $now);
            });
            // The dossiers play it from now on: what the previous one memoised is forgotten (one request in production).
            $this->currentMission->reset();
            foreach ($played ? $row['plays'] : [] as $play) {
                if (isset($dossiers[$play['rank']])) {
                    [$dossier, $student] = $dossiers[$play['rank']];
                    $this->playAs($assignment, $row, $play, $dossier, $student, $now);
                }
            }
        }

        return $given;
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
     * @param DemoSecondYearMission $row
     */
    private function missionOf(Dossier $template, User $teacher, array $row, int $index, \DateTimeImmutable $now): Mission
    {
        foreach ($this->missions->findByAuthor($teacher) as $mission) {
            if ($mission->getTitle() === $row['title'] && $mission->getTemplate() === $template && $this->status->isRecorded($mission)) {
                return $mission;
            }
        }

        return $this->make($template, $teacher, $row, $index, $now);
    }

    /**
     * That mission made on the template, its answer key played and recorded - a teacher's, or the common library's when
     * a command writes it (step 12.4, DeliveredMissions): its prelude is then kept on it, and played in the answer key's
     * copy as it will be in each student's dossier.
     *
     * @param DemoSecondYearMission $row
     */
    public function make(Dossier $template, User|string $teacher, array $row, int $index, \DateTimeImmutable $now, ?MissionPrelude $prelude = null): Mission
    {
        $mission = $this->sheet->create($template, $row['title'], $teacher, $now);
        $this->sheet->describe($mission, $row['title'], $row['statement'], array_map(static fn ($module): string => $module->value, $row['modules']), $teacher);
        $this->sheet->setTasks($mission, $row['tasks'], $teacher);
        $this->sheet->aimAt($mission, $row['activities'], $teacher);
        $this->sheet->settle($mission, $row['level'], $row['behaviour'], false, $teacher);
        $mission->startWith($prelude?->toArray());
        $copy = $this->answerKeys->play($mission, $teacher, $now);
        if (null === $prelude && [] !== $row['setup']) {
            $this->context->within($copy, fn () => $this->gestures->play($copy, $row['setup'], $teacher, $now, $this->source->origin('second_year_missions')));
            $this->answerKeys->rebase($mission);
        }
        $this->context->within($copy, function () use ($mission, $copy, $row, $index, $teacher, $now): void {
            $this->gestures->play($copy, $row['answerGestures'], $teacher, $now, $this->source->origin('second_year_missions'));
            if (null !== $row['costStudy']) {
                $this->costStudies->write($copy, $row['costStudy'], $teacher, 'second_year_missions.yaml : missions['.$index.'].answer.cost_study');
            }
            $this->saveQueries($copy, $row, self::keyed($mission, $row, $row['queries']), $teacher, 'answer');
            $this->entityManager->flush();
        });
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /**
     * A student's play: the statement's study, the queries saved and joined to their tasks, the
     * declared tasks ticked; then the activity noted and, when asked, the hand-in.
     *
     * @param DemoSecondYearMission $row
     * @param DemoPlay              $play
     */
    private function playAs(MissionAssignment $assignment, array $row, array $play, Dossier $dossier, User $student, \DateTimeImmutable $now): void
    {
        $this->context->within($dossier, function () use ($row, $play, $dossier, $student, $now): void {
            $this->gestures->play($dossier, $play['gestures'], $student, $now, $this->source->origin('second_year_missions'));
            if ($play['study'] && null !== $row['costStudy']) {
                $study = ['label' => str_replace('(corrigé)', '(mission)', $row['costStudy']['label'])] + $row['costStudy'];
                $this->costStudies->write($dossier, $study, $student, 'second_year_missions.yaml : '.$row['title'].' : rang '.$play['rank']);
            }
            $mission = $this->currentMission->of($dossier) ?? throw new \LogicException('The dossier plays the mission just given.');
            $this->saveQueries($dossier, $row, self::keyed($mission, $row, $play['queries']), $student, 'rang '.$play['rank']);
            foreach (self::keyed($mission, $row, array_fill_keys($play['declare'], '')) as $key => $unused) {
                $this->studentMissions->declare($dossier, $key, true, $student);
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

    /**
     * The file's task keys turned into the mission's: MissionSheet gives each task a key of its own,
     * the file's are read by the tasks' order.
     *
     * @param DemoSecondYearMission $row
     * @param array<string, string> $byFileKey
     *
     * @return array<string, string>
     */
    private static function keyed(Mission $mission, array $row, array $byFileKey): array
    {
        $keys = [];
        foreach ($mission->getTasks() as $rank => $task) {
            $keys[$row['tasks'][$rank]['key'] ?? ''] = $task['key'];
        }
        $keyed = [];
        foreach ($byFileKey as $fileKey => $value) {
            $keyed[$keys[$fileKey] ?? throw new \LogicException('No task '.$fileKey.' in '.$row['title'].'.')] = $value;
        }

        return $keyed;
    }

    /**
     * Saves each query on the dossier's base with its result, joined to its task.
     *
     * @param DemoSecondYearMission $row
     * @param array<string, string> $queries by task key
     */
    private function saveQueries(Dossier $dossier, array $row, array $queries, User|string $actor, string $who): void
    {
        if ([] === $queries) {
            return;
        }
        $titles = [];
        foreach ($this->currentMission->of($dossier)?->getTasks() ?? $this->status->missionOf($dossier)?->getTasks() ?? [] as $task) {
            $titles[$task['key']] = $task['title'];
        }
        $path = $this->databases->write($dossier);
        try {
            foreach ($queries as $key => $text) {
                $saved = $this->sqlQueries->save($dossier, null, $titles[$key] ?? $key, $text, SqlDatabaseFile::run($path, $text)->toArray(), $key, $actor);
                if ([] !== $saved['errors']) {
                    throw new \InvalidArgumentException(\sprintf('second_year_missions.yaml : %s, %s, %s : %s', $row['title'], $who, $key, implode(' ', $saved['errors'])));
                }
            }
        } finally {
            @unlink($path);
        }
    }
}
