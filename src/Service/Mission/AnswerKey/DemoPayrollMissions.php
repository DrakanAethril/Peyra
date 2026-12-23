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
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Mission\Preparation\MissionPrelude;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The payroll missions of the demonstration (step 9A.14, the source's `payroll_missions`, DemoPayrollMissionFile),
 * given to a distribution of a template in development: each created in the name of the distribution's author through
 * the mission's own door, its answer key's copy moved to the mission's date and played - each gesture through the door
 * its screen uses (AnswerGestures) - and recorded; then the distribution's dossiers moved to that
 * date, the mission given, and its first students' plays made the same way, their declared tasks ticked, handed in.
 * Beside AnswerKeys because it plays answer keys (AnswerKeyStaysHomeTest).
 *
 * @phpstan-import-type DemoPayrollMission from DemoPayrollMissionFile
 * @phpstan-import-type PayrollGesture from DemoPayrollMissionFile
 * @phpstan-import-type PayrollMonth from DemoPayrollMissionFile
 * @phpstan-import-type PayrollTerms from DemoPayrollMissionFile
 */
final readonly class DemoPayrollMissions
{
    /** The part of the demonstration's source the missions are read from. */
    private const string PART = 'payroll_missions';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionRepository $missions,
        private MissionSheet $sheet,
        private AnswerKeys $answerKeys,
        private AnswerKeyStatus $status,
        private MissionAssignments $assignments,
        private MissionAssignmentRepository $assignmentRepository,
        private Distributions $distributions,
        private DistributionCopyRepository $copies,
        private DossierDates $dates,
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

    /** The same door on another source's `payroll_missions` (a case of `fixtures/cases/`, step 9B.8). */
    public function from(DossierSource $source): self
    {
        return clone($this, ['source' => $source]);
    }

    /** The demonstration's file, its source's `payroll_missions`. */
    public function file(): DemoPayrollMissionFile
    {
        return DemoPayrollMissionFile::fromArray($this->source->part(self::PART), $this->source->origin(self::PART));
    }

    /** Whether the mission of that key (the file's) is already given to the distribution. */
    public function isGiven(Distribution $distribution, string $key): bool
    {
        $titles = array_map(static fn (array $row): string => $row['title'], array_filter($this->file()->missions, static fn (array $row): bool => $row['key'] === $key));
        foreach ($this->assignmentRepository->findBy(['distribution' => $distribution]) as $assignment) {
            if (\in_array($assignment->getMission()->getTitle(), $titles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Gives each mission of the file to the distribution, in order (one already given is skipped); `$played` asks for
     * its students' plays; `$only` keeps the one mission of that key (one distribution each: the plays of two missions
     * would meet on one dossier's payroll). A mission's `setup` is played in every dossier of the distribution before
     * it is given. Answers the missions.
     *
     * @return list<Mission>
     */
    public function give(Distribution $distribution, DemoPayrollMissionFile $file, bool $played, \DateTimeImmutable $now, ?string $only = null): array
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
        foreach ($file->missions as $row) {
            if (null !== $only && $row['key'] !== $only) {
                continue;
            }
            $mission = $this->missionOf($template, $teacher, $row, $now);
            $given[] = $mission;
            if (null !== $this->assignmentRepository->findOneFor($mission, $distribution)) {
                continue;
            }
            // The date moved, the setup and the mission given in one transaction (review 9A.R1): the setup is no idempotent
            // gesture, and a run cut short after it left every dossier months ahead, the mission not given - the next run
            // played the setup again and was refused (« Le mois de paie ouvert est 2026-10 »). The plays come after.
            $assignment = $this->entityManager->wrapInTransaction(function () use ($distribution, $mission, $row, $dossiers, $teacher, $now): MissionAssignment {
                $this->distributions->moveDate($distribution, $row['date'], $teacher, $now, static fn (): bool => true);
                foreach ([] === $row['setup'] ? [] : $dossiers as [$dossier]) {
                    $this->context->within($dossier, function () use ($dossier, $row, $teacher, $now): void {
                        $this->gestures->play($dossier, $row['setup'], $teacher, $now, $this->source->origin(self::PART));
                        $this->entityManager->flush();
                    });
                }

                return $this->assignments->give($mission, $distribution, $now->modify('+'.$row['dueDays'].' days'), $teacher, $now);
            });
            $this->currentMission->reset();
            foreach ($played ? $row['plays'] : [] as $play) {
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

    /**
     * The teacher's mission of that title on the template, created, its answer key played at the mission's date and
     * recorded.
     *
     * @param DemoPayrollMission $row
     */
    private function missionOf(Dossier $template, User $teacher, array $row, \DateTimeImmutable $now): Mission
    {
        foreach ($this->missions->findByAuthor($teacher) as $mission) {
            if ($mission->getTitle() === $row['title'] && $mission->getTemplate() === $template && $this->status->isRecorded($mission)) {
                return $mission;
            }
        }

        return $this->make($template, $teacher, $row, $now);
    }

    /**
     * That mission made on the template, its answer key played and recorded - a teacher's, or the common library's when
     * a command writes it (step 12.4, DeliveredMissions): its prelude is then kept on it, and played in the answer key's
     * copy as it will be in each student's dossier.
     *
     * @param DemoPayrollMission $row
     */
    public function make(Dossier $template, User|string $teacher, array $row, \DateTimeImmutable $now, ?MissionPrelude $prelude = null): Mission
    {
        $mission = $this->sheet->create($template, $row['title'], $teacher, $now);
        $this->sheet->describe($mission, $row['title'], $row['statement'], array_map(static fn ($module): string => $module->value, $row['modules']), $teacher);
        $this->sheet->setTasks($mission, $row['tasks'], $teacher);
        $this->sheet->aimAt($mission, $row['activities'], $teacher);
        $this->sheet->settle($mission, $row['level'], $row['behaviour'], false, $teacher);
        $mission->startWith($prelude?->toArray());
        $copy = $this->answerKeys->play($mission, $teacher, $now);
        if (null === $prelude) {
            $this->dates->move($copy, $row['date'], $teacher, $now);
            $this->entityManager->flush();
        }
        if (null === $prelude && [] !== $row['setup']) {
            $this->context->within($copy, fn () => $this->gestures->play($copy, $row['setup'], $teacher, $now, $this->source->origin(self::PART)));
            $this->answerKeys->rebase($mission);
        }
        $this->context->within($copy, fn () => $this->gestures->play($copy, $row['answer'], $teacher, $now, $this->source->origin(self::PART)));
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /**
     * The file's task keys turned into the mission's (MissionSheet gives each task a key of its own; the file's are read
     * by the tasks' order).
     *
     * @param DemoPayrollMission $row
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
