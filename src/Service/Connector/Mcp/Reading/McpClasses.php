<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\DistributionCopyState;
use App\Enum\Mission\FollowState;
use App\Enum\Shared\BtsProcess;
use App\Repository\Audit\AuditEventRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Identity\EnrolmentRepository;
use App\Repository\Identity\SchoolClassRepository;
use App\Repository\Identity\SchoolYearRepository;
use App\Repository\Identity\UserRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Security\Voter\DistributionVoter;
use App\Security\Voter\SchoolClassVoter;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Identity\ClassBoard;
use App\Service\Mission\Correction\CorrectionBoard;
use App\Service\Mission\Correction\CorrectionCopy;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Follow\MissionFollowBoard;
use App\Service\Mission\Follow\MissionFollowRow;
use App\Service\Shared\Referential\Referential;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What the connector reads of a teacher's classes (conception § 17.13.1, step 10.15), through the screens' own doors:
 * the classes as Classes › Classes de l'année lists them (ClassBoard, SchoolClassVoter), the teacher's own distributions
 * (DistributionVoter::MANAGE: the author alone), where each copy stands as the live follow-up reads it
 * (MissionFollowBoard) and the gaps as the correction screen names them (MissionCorrections - deliberately in
 * AnswerKeyStaysHomeTest's list, and nothing else of the answer key), the levels the teacher decided read as they are.
 *
 * Nothing of a student's dossier crosses (no entry, pièce, statement nor query), no exam is read (an exam's
 * distribution and its mission are « introuvables »), nothing is written. Students' names leave through `get()` and
 * `progress()` alone, the two tools that may carry them; `classes()` and `activity()` answer figures.
 */
final readonly class McpClasses
{
    /** The days `class_activity` reads by default, today included. */
    public const int DEFAULT_DAYS = 14;

    /** The longest period `class_activity` reads at once. */
    public const int MAX_DAYS = 62;

    /** The most frequent gaps `class_activity` lists for a mission. */
    public const int FREQUENT_GAPS = 10;

    /** The gaps `class_progress` lists for one copy at most. */
    public const int COPY_GAPS = 150;

    public function __construct(
        private ClassBoard $board,
        private SchoolClassRepository $classes,
        private SchoolYearRepository $years,
        private EnrolmentRepository $enrolments,
        private UserRepository $users,
        private DistributionRepository $distributions,
        private DistributionCopyRepository $copies,
        private MissionAssignmentRepository $assignments,
        private ExamSessionRepository $exams,
        private MissionFollowBoard $follow,
        private MissionCorrections $corrections,
        private Referential $referential,
        private AuditEventRepository $trail,
        private AuthorizationCheckerInterface $authorization,
        private McpLinks $links,
    ) {
    }

    /**
     * `class_list`: the year's classes as the screen lists them, the teacher's own first, each with the teacher's
     * distributions in it and the missions given to them. No name.
     *
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    public function classes(User $teacher, string $year): array
    {
        $schoolYear = $this->year($year);
        $own = $this->ownDistributions($teacher);
        $counts = $this->copies->countByState($own);
        $classes = [];
        foreach ($this->board->rows($schoolYear, $teacher) as $row) {
            $class = $row->schoolClass;
            if (!$this->authorization->isGranted(SchoolClassVoter::VIEW, $class)) {
                continue;
            }
            $distributions = array_values(array_filter($own, static fn (Distribution $one): bool => $one->getSchoolClass() === $class));
            $missions = [];
            foreach ($this->givenTo($distributions) as $assignment) {
                $missions[] = [
                    'assignmentId' => $assignment->getId(),
                    'title' => $assignment->getMission()->getTitle(),
                    'distributionId' => $assignment->getDistribution()->getId(),
                    'dueAt' => $assignment->getDueAt()->format(\DATE_ATOM),
                ];
            }
            $classes[] = [
                'classId' => $class->getId(),
                'name' => $class->getName(),
                'level' => $class->getLevel()->label(),
                'test' => $class->isTest(),
                'students' => $row->students,
                'mine' => $row->mine,
                'distributions' => array_map(fn (Distribution $one): array => $this->distributionLine($one, $counts[(int) $one->getId()] ?? []), $distributions),
                'missions' => $missions,
            ];
        }

        return ['year' => $schoolYear->getLabel(), 'current' => $schoolYear->isCurrent(), 'classes' => $classes];
    }

    /**
     * `class_get`: the class's students (an opaque id and « Prénom Nom », their directory groups) and the groups of the
     * teacher's distributions in it. Names cross here.
     *
     * @return array<string, mixed>
     */
    public function get(User $teacher, SchoolClass $class): array
    {
        $students = [];
        foreach ($this->enrolments->findByClass($class) as $enrolment) {
            $student = $enrolment->getStudent();
            $students[] = ['studentId' => $student->getId(), 'name' => $student->getDisplayName(), 'directoryGroups' => $student->getDirectoryGroups()];
        }
        $groups = [];
        foreach ($this->ownDistributions($teacher) as $distribution) {
            if ($distribution->getSchoolClass() !== $class) {
                continue;
            }
            $copies = array_values(array_filter($this->copies->findByDistribution($distribution), static fn (DistributionCopy $copy): bool => null === $copy->getStudent()));
            $members = $this->membersOf($copies);
            foreach ($copies as $copy) {
                $groups[] = ['distributionId' => $distribution->getId(), 'title' => $distribution->getTitle(), 'group' => $this->holder($copy, $members)['group'] ?? null];
            }
        }

        return [
            'class' => ['classId' => $class->getId(), 'name' => $class->getName(), 'year' => $class->getSchoolYear()->getLabel(), 'link' => $this->links->schoolClass($class)],
            'students' => $students,
            'groups' => $groups,
        ];
    }

    /**
     * `class_activity`: figures only - students active day by day in the teacher's distributions, and for each mission
     * given where its copies stand, the tasks done, the correction and the most frequent gaps.
     *
     * @param list<Distribution> $distributions the teacher's own, none of an exam
     *
     * @return array<string, mixed>
     */
    public function activity(array $distributions, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $now): array
    {
        $dossierIds = [];
        foreach ($distributions as $distribution) {
            foreach ($this->copies->findByDistribution($distribution) as $copy) {
                if (null !== $copy->getDossier()) {
                    $dossierIds[] = (int) $copy->getDossier()->getId();
                }
            }
        }
        $counted = $this->trail->countStudentsByDay($dossierIds, $from, $to->modify('+1 day'));
        $days = [];
        for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
            $days[] = ['day' => $day->format('Y-m-d'), 'students' => $counted[$day->format('Y-m-d')] ?? 0];
        }
        $missions = [];
        foreach ($this->givenTo($distributions) as $assignment) {
            $missions[] = $this->missionFigures($assignment, $now);
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'distributions' => array_map(static fn (Distribution $one): int => (int) $one->getId(), $distributions),
            'activeStudents' => $days,
            'missions' => $missions,
        ];
    }

    /**
     * `class_progress`: one row per copy of the distribution - its student, or its group and members -, where it stands
     * on the mission (the latest given, or the one asked), and, for one student, the detail of their copy. Names cross
     * here.
     *
     * @return array<string, mixed>
     *
     * @throws McpToolException
     */
    public function progress(Distribution $distribution, ?MissionAssignment $assignment, ?int $studentId, int $page, \DateTimeImmutable $now): array
    {
        $copies = $this->copies->findByDistribution($distribution);
        $members = $this->membersOf($copies);
        $rows = [];
        $corrections = [];
        $activities = [];
        $header = null;
        if (null !== $assignment) {
            foreach ($this->follow->read($assignment, $now)->rows as $row) {
                $rows[(int) $row->dossier->getId()] = $row;
            }
            $board = $this->corrections->read($assignment, $now);
            foreach ($board->copies as $copy) {
                $corrections[(int) $copy->dossier->getId()] = $copy;
            }
            $activities = $assignment->getMission()->getActivities();
            $header = $this->missionHeader($assignment, $board, $now);
        }
        $lines = [];
        $detail = null;
        foreach ($copies as $copy) {
            $dossierId = $copy->getDossier()?->getId();
            $row = null === $dossierId ? null : ($rows[$dossierId] ?? null);
            $correction = null === $dossierId ? null : ($corrections[$dossierId] ?? null);
            $line = [
                ...$this->holder($copy, $members),
                'copy' => $copy->getState()->value,
                ...(null === $assignment ? [] : $this->standing($assignment, $row, $correction, $activities, $now)),
            ];
            $lines[] = $line;
            if (null !== $studentId && \in_array($studentId, $copy->studentIds(), true)) {
                $detail = [...$line, ...$this->copyDetail($row, $correction, $activities)];
            }
        }
        $answer = [
            'distribution' => ['distributionId' => $distribution->getId(), 'title' => $distribution->getTitle(), 'classId' => $distribution->getSchoolClass()->getId(), 'class' => $distribution->getSchoolClass()->getName()],
            'mission' => $header,
            'activities' => array_map(fn (string $code): array => ['code' => $code, 'title' => $this->referential->activity($code)->title ?? $code], $activities),
        ];
        if (null !== $studentId) {
            if (null === $detail) {
                throw new McpToolException('Étudiant introuvable dans cette distribution : donne un `studentId` lu par `class_get` ou dans les lignes de `class_progress`.');
            }

            return $answer + ['copy' => $detail];
        }

        return $answer + McpPage::of($lines, $page);
    }

    /**
     * The class asked, as the screens let the teacher read it.
     *
     * @throws McpToolException
     */
    public function schoolClass(int $id): SchoolClass
    {
        $class = $this->classes->find($id);
        if (!$class instanceof SchoolClass || !$this->authorization->isGranted(SchoolClassVoter::VIEW, $class)) {
            throw new McpToolException('Classe introuvable : donne un `classId` lu par `class_list`.');
        }

        return $class;
    }

    /**
     * A distribution of the teacher's own, not an exam's.
     *
     * @throws McpToolException
     */
    public function distribution(int $id): Distribution
    {
        $distribution = $this->distributions->find($id);
        if (!$distribution instanceof Distribution || !$this->authorization->isGranted(DistributionVoter::MANAGE, $distribution) || [] !== $this->exams->byDistribution([$distribution])) {
            throw new McpToolException('Distribution introuvable : donne le `distributionId` d’une de tes distributions (`class_list`).');
        }

        return $distribution;
    }

    /**
     * A mission given to a distribution of the teacher's own, not an exam's.
     *
     * @throws McpToolException
     */
    public function assignment(int $id): MissionAssignment
    {
        $assignment = $this->assignments->find($id);
        if (!$assignment instanceof MissionAssignment || !$this->authorization->isGranted(DistributionVoter::MANAGE, $assignment->getDistribution()) || null !== $this->exams->findOneByAssignment($assignment)) {
            throw new McpToolException('Mission donnée introuvable : donne l’`assignmentId` d’une mission donnée à une de tes distributions (`class_list`).');
        }

        return $assignment;
    }

    /** The mission a distribution's dossiers play now: the latest given to it, or null. */
    public function current(Distribution $distribution): ?MissionAssignment
    {
        return $this->givenTo([$distribution])[0] ?? null;
    }

    /**
     * The teacher's own distributions in a class, but an exam's.
     *
     * @return list<Distribution>
     */
    public function ownIn(User $teacher, SchoolClass $class): array
    {
        return array_values(array_filter($this->ownDistributions($teacher), static fn (Distribution $one): bool => $one->getSchoolClass() === $class));
    }

    /** @return list<Distribution> the teacher's distributions, newest first, without the exams' */
    private function ownDistributions(User $teacher): array
    {
        $own = $this->distributions->findByAuthor($teacher);
        $exams = $this->exams->byDistribution($own);

        return array_values(array_filter($own, static fn (Distribution $one): bool => !isset($exams[(int) $one->getId()])));
    }

    /**
     * The missions given to these distributions, the latest first, but an exam's.
     *
     * @param list<Distribution> $distributions
     *
     * @return list<MissionAssignment>
     */
    private function givenTo(array $distributions): array
    {
        if ([] === $distributions) {
            return [];
        }
        $given = $this->assignments->findBy(['distribution' => $distributions], ['givenAt' => 'DESC', 'id' => 'DESC']);

        return array_values(array_filter($given, fn (MissionAssignment $one): bool => null === $this->exams->findOneByAssignment($one)));
    }

    /** @throws McpToolException */
    private function year(string $label): SchoolYear
    {
        if ('' === $label) {
            return $this->years->findCurrent() ?? throw new McpToolException('Aucune année scolaire n’est l’année courante : demande l’année voulue (`year`, « 2025-2026 »).');
        }
        $labels = [];
        foreach ($this->years->findAllNewestFirst() as $year) {
            if ($year->getLabel() === $label) {
                return $year;
            }
            $labels[] = $year->getLabel();
        }

        throw new McpToolException(\sprintf('Année « %s » inconnue. Années : %s.', $label, implode(', ', $labels)));
    }

    /**
     * @param array<string, int> $counts the copies by state value
     *
     * @return array<string, mixed>
     */
    private function distributionLine(Distribution $distribution, array $counts): array
    {
        return [
            'distributionId' => $distribution->getId(),
            'templateId' => $distribution->getTemplate()?->getId(),
            'title' => $distribution->getTitle(),
            'mode' => $distribution->getMode()->value,
            'startDate' => $distribution->getStartDate()->format('Y-m-d'),
            'copies' => [
                'ready' => $counts[DistributionCopyState::Ready->value] ?? 0,
                'pending' => ($counts[DistributionCopyState::Waiting->value] ?? 0) + ($counts[DistributionCopyState::Copying->value] ?? 0),
                'failed' => $counts[DistributionCopyState::Failed->value] ?? 0,
            ],
        ];
    }

    /**
     * The members of the group copies, by id.
     *
     * @param list<DistributionCopy> $copies
     *
     * @return array<int, User>
     */
    private function membersOf(array $copies): array
    {
        $ids = [];
        foreach ($copies as $copy) {
            if (null === $copy->getStudent()) {
                array_push($ids, ...$copy->studentIds());
            }
        }
        $members = [];
        foreach ([] === $ids ? [] : $this->users->findBy(['id' => array_values(array_unique($ids))]) as $user) {
            $members[(int) $user->getId()] = $user;
        }

        return $members;
    }

    /**
     * Who a copy is for: its student, or its group with each member's profile.
     *
     * @param array<int, User> $members
     *
     * @return array<string, mixed>
     */
    private function holder(DistributionCopy $copy, array $members): array
    {
        $student = $copy->getStudent();
        if (null !== $student) {
            return ['student' => ['studentId' => $student->getId(), 'name' => $student->getDisplayName()]];
        }

        return ['group' => [
            'name' => (string) $copy->getGroupName(),
            'members' => array_map(static fn (array $member): array => [
                'studentId' => $member['student'],
                'name' => isset($members[$member['student']]) ? $members[$member['student']]->getDisplayName() : '?',
                'profile' => $member['profile']?->label(),
            ], $copy->getMembers()),
        ]];
    }

    /**
     * Where one copy stands on the mission, as the follow-up and the correction read it.
     *
     * @param list<string> $activities the mission's
     *
     * @return array<string, mixed>
     */
    private function standing(MissionAssignment $assignment, ?MissionFollowRow $row, ?CorrectionCopy $correction, array $activities, \DateTimeImmutable $now): array
    {
        if (null === $row) {
            return ['state' => null];
        }

        return [
            'state' => $row->state->value,
            'blockedMinutes' => $row->blockedMinutes,
            'submittedAt' => $row->submittedAt?->format(\DATE_ATOM),
            'late' => self::late($assignment, $row, $now),
            'tasks' => ['done' => $row->done, 'total' => \count($row->tasks)],
            'lastActiveAt' => $row->lastActiveAt?->format(\DATE_ATOM),
            'gaps' => null === $correction?->comparison ? null : ['total' => $correction->gapCount(), 'byActivity' => $this->gapsByActivity($correction, $activities)],
            'decided' => self::decided($correction),
        ];
    }

    /**
     * One copy's tasks and its gaps in words, as the correction screen names them.
     *
     * @param list<string> $activities
     *
     * @return array<string, mixed>
     */
    private function copyDetail(?MissionFollowRow $row, ?CorrectionCopy $correction, array $activities): array
    {
        if (null === $row) {
            return [];
        }
        $origins = null === $correction ? [] : self::origins([$correction]);
        $gaps = [];
        foreach ($correction->gaps ?? [] as $gap) {
            $gaps[] = ['text' => $gap['text'], 'activities' => $this->activitiesOf($origins[$gap['signature']] ?? 'entries', $activities)];
        }
        $detail = [
            'taskStates' => array_map(static fn (array $task): array => ['key' => $task['key'], 'title' => $task['title'], 'status' => $task['status']->value], $row->tasks),
            'gapList' => \array_slice($gaps, 0, self::COPY_GAPS),
        ];
        if (\count($gaps) > self::COPY_GAPS) {
            $detail['truncated'] = ['gapList' => \sprintf('%d sur %d : l’écran de correction les montre tous', self::COPY_GAPS, \count($gaps))];
        }

        return $detail;
    }

    /** @return array<string, mixed> */
    private function missionHeader(MissionAssignment $assignment, CorrectionBoard $board, \DateTimeImmutable $now): array
    {
        return [
            'assignmentId' => $assignment->getId(),
            'title' => $assignment->getMission()->getTitle(),
            'dueAt' => $assignment->getDueAt()->format(\DATE_ATOM),
            'due' => $assignment->getDueAt() < $now,
            'hasAnswerKey' => $board->hasAnswerKey,
            'correctionPublished' => $assignment->isCorrectionPublished(),
            'link' => $this->links->follow($assignment),
        ];
    }

    /**
     * A mission's figures for `class_activity`: copies by state, late, tasks, the correction and its frequent gaps.
     *
     * @return array<string, mixed>
     */
    private function missionFigures(MissionAssignment $assignment, \DateTimeImmutable $now): array
    {
        $view = $this->follow->read($assignment, $now);
        $board = $this->corrections->read($assignment, $now);
        $activities = $assignment->getMission()->getActivities();
        $late = 0;
        $doneCounts = [];
        $doneSum = 0;
        foreach ($view->rows as $row) {
            $late += self::late($assignment, $row, $now) ? 1 : 0;
            $doneCounts[$row->done] = ($doneCounts[$row->done] ?? 0) + 1;
            $doneSum += $row->done;
        }
        ksort($doneCounts);
        $levels = [];
        foreach ($activities as $code) {
            $levels[$code] = [];
        }
        foreach ($board->copies as $copy) {
            foreach (self::decided($copy) ?? [] as $code => $label) {
                $levels[$code][$label] = ($levels[$code][$label] ?? 0) + 1;
            }
        }
        $origins = self::origins($board->copies);
        $frequent = [];
        foreach (\array_slice($board->byError(), 0, self::FREQUENT_GAPS) as $error) {
            // byError() keeps a gap's first wording: the signature is the one of the first copy's gap that reads so.
            $signature = '';
            foreach ($error['copies'][0]->gaps ?? [] as $gap) {
                if ($gap['text'] === $error['text']) {
                    $signature = $gap['signature'];
                    break;
                }
            }
            $frequent[] = ['text' => $error['text'], 'copies' => $error['count'], 'activities' => $this->activitiesOf($origins[$signature] ?? 'entries', $activities)];
        }
        $counts = $view->counts();

        return [
            ...$this->missionHeader($assignment, $board, $now),
            'distributionId' => $assignment->getDistribution()->getId(),
            'copies' => $view->count(),
            'states' => [
                FollowState::Preparing->value => $counts[FollowState::Preparing->value],
                FollowState::NotStarted->value => $counts[FollowState::NotStarted->value],
                FollowState::InProgress->value => $counts[FollowState::InProgress->value],
                FollowState::Blocked->value => $counts[FollowState::Blocked->value],
                FollowState::Submitted->value => $counts[FollowState::Submitted->value],
            ],
            'late' => $late,
            'tasks' => [
                'total' => \count($assignment->getMission()->getTasks()),
                'averageDone' => 0 === $view->count() ? 0.0 : round($doneSum / $view->count(), 1),
                'copiesByDone' => array_map(static fn (int $done, int $copies): array => ['done' => $done, 'copies' => $copies], array_keys($doneCounts), array_values($doneCounts)),
            ],
            'correction' => [
                'compared' => \count(array_filter($board->copies, static fn (CorrectionCopy $copy): bool => null !== $copy->comparison)),
                'decided' => $board->decidedCount(),
                'levels' => $levels,
            ],
            'frequentGaps' => $frequent,
        ];
    }

    /**
     * « En retard »: handed in after the due date - the follow-up's badge -, or not handed in once the due date passed.
     */
    private static function late(MissionAssignment $assignment, MissionFollowRow $row, \DateTimeImmutable $now): bool
    {
        return null !== $row->submittedAt ? $row->late : $assignment->getDueAt() < $now;
    }

    /** @return array<string, string>|null the levels the teacher decided, by activity code; null before any decision */
    private static function decided(?CorrectionCopy $copy): ?array
    {
        if (null === $copy?->assessment) {
            return null;
        }

        return array_map(static fn ($level): string => $level->label(), $copy->assessment->getLevels());
    }

    /**
     * Where each gap comes from, by signature: the electronic invoicing's, the payroll's; the others are the entries' and
     * the pièces'.
     *
     * @param list<CorrectionCopy> $copies
     *
     * @return array<string, string>
     */
    private static function origins(array $copies): array
    {
        $origins = [];
        foreach ($copies as $copy) {
            foreach ($copy->einvoicing->gaps ?? [] as $gap) {
                $origins[$gap->signature()] = 'einvoicing';
            }
            foreach ($copy->payroll->gaps ?? [] as $gap) {
                $origins[$gap->signature()] = 'payroll';
            }
        }

        return $origins;
    }

    /**
     * The activities a gap weighs on, as the correction proposes their levels: the entries' and pièces' on every activity
     * of the mission, the electronic invoicing's on those of P1 and P3, the payroll's on those of P4.
     *
     * @param list<string> $activities
     *
     * @return list<string>
     */
    private function activitiesOf(string $origin, array $activities): array
    {
        return array_values(array_filter($activities, fn (string $code): bool => match ($origin) {
            'einvoicing' => \in_array($this->referential->activity($code)?->process, [BtsProcess::P1, BtsProcess::P3], true),
            'payroll' => BtsProcess::P4 === $this->referential->activity($code)?->process,
            default => true,
        }));
    }

    /**
     * @param list<string> $activities
     *
     * @return array<string, int> the copy's gaps weighing on each activity
     */
    private function gapsByActivity(CorrectionCopy $copy, array $activities): array
    {
        $origins = self::origins([$copy]);
        $counts = array_fill_keys($activities, 0);
        foreach ($copy->gaps as $gap) {
            foreach ($this->activitiesOf($origins[$gap['signature']] ?? 'entries', $activities) as $code) {
                ++$counts[$code];
            }
        }

        return $counts;
    }
}
