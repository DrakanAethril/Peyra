<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Dossier;
use App\Entity\Exam\ExamCandidate;
use App\Entity\Exam\ExamSession;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Repository\Banking\BankStatementRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamCandidateRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Identity\EnrolmentRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Banking\Reconciliation\Pointings;
use App\Service\Dossier\Demo\DemoExamFile;
use App\Service\Dossier\Distribution\DistributionRunner;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Exam\ExamCandidates;
use App\Service\Exam\ExamChoices;
use App\Service\Exam\ExamLocks;
use App\Service\Exam\ExamPlan;
use App\Service\Exam\ExamSessions;
use App\Service\Exam\ExamSettlements;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Preparation\MissionPrelude;
use App\Service\Shared\Assistance\StudentAssistance;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The two mock exams of lot 6 the second-year class sits in development (step 6.5a,
 * `fixtures/demo/exams.yaml`): each subject a mission created in the name of the class's first teacher
 * through the mission's own door, its answer key played in the answer key's copy - the statement lines
 * the books lack entered through « Générer l'écriture », AnswerGestures' gestures, the queries joined
 * to their tasks - and recorded; then the session prepared through ExamSessions on every enrolled
 * student, the extra time read from the fiche (written there first, through StudentAssistance). An exam
 * the file says started was given its start that long ago, in real time, and played since through the
 * exam's own doors at the moments the file names - each candidate's page asking for its state, a cut and
 * the time given back, queries saved, a hand-in -, then settled: the others reached their deadline. Beside
 * AnswerKeys because it plays answer keys (AnswerKeyStaysHomeTest); called by app:dev:dossiers only. An
 * exam already prepared (its preparation key) is left as it is.
 *
 * @phpstan-import-type DemoExam from DemoExamFile
 * @phpstan-import-type DemoExamMission from DemoExamFile
 */
final readonly class DemoExams
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionRepository $missions,
        private MissionSheet $sheet,
        private AnswerKeys $answerKeys,
        private AnswerKeyStatus $status,
        private DossierContext $context,
        private AnswerGestures $gestures,
        private Pointings $pointings,
        private BankStatementRepository $statements,
        private SqlQueries $sqlQueries,
        private SqlDatabaseFile $databases,
        private CurrentMission $currentMission,
        private EnrolmentRepository $enrolments,
        private StudentAssistance $studentAssistance,
        private ExamSessions $examSessions,
        private ExamCandidates $examCandidates,
        private ExamSettlements $settlements,
        private ExamSessionRepository $sessions,
        private ExamCandidateRepository $candidates,
        private ExamLocks $locks,
        private DistributionCopyRepository $copies,
        private DistributionRunner $runner,
        private DossierSource $source,
    ) {
    }

    /** The source's file, its `exams`. */
    public function file(): DemoExamFile
    {
        return DemoExamFile::fromArray($this->source->part('exams'), $this->source->origin('exams'));
    }

    /** The same door on another source (step 12.4, DeliveredMissions). */
    public function from(DossierSource $source): self
    {
        return clone($this, ['source' => $source]);
    }

    /** The preparation key of a demonstration exam in a class: the same exam is never prepared twice. */
    public static function prepareKey(string $key, SchoolClass $class): string
    {
        return md5('demo-exam-'.$key.'-'.$class->getId());
    }

    /**
     * Prepares each exam of the file in the class, `$templates` the demonstration's by the file's name
     * (`quarter`, `year`); one already prepared is skipped. Answers a line per exam prepared.
     *
     * @param array<string, Dossier> $templates
     *
     * @return list<string>
     */
    public function install(SchoolClass $class, User $teacher, array $templates, \DateTimeImmutable $now): array
    {
        $file = $this->file();
        $classId = (int) $class->getId();
        $teacherId = (int) $teacher->getId();
        $said = [];
        foreach ($file->exams as $exam) {
            $class = $this->entityManager->find(SchoolClass::class, $classId) ?? throw new \LogicException('The class exists.');
            $key = self::prepareKey($exam['key'], $class);
            $template = $templates[$exam['template']] ?? null;
            if (null !== $this->sessions->findOneByPrepareKey($key) || null === $template) {
                continue;
            }
            $session = $exam['session'];
            $start = null === $session['started'] ? null : self::toTheMinute($now->modify('-'.$session['started'].' minutes'));
            $preparedAt = null === $start ? $now->modify('-30 minutes') : $start->modify('-1 hour');
            $teacher = $this->entityManager->find(User::class, $teacherId) ?? throw new \LogicException('The teacher exists.');
            $template = $this->entityManager->find(Dossier::class, $template->getId()) ?? throw new \LogicException('The template exists.');
            $mission = $this->missionOf($template, $teacher, $exam['mission'], $preparedAt);
            $sessionId = $this->prepare($class, $teacher, $mission, $exam, $key, $start, $preparedAt);
            if (null !== $start) {
                $this->play($sessionId, $exam, $start, $file->presenceSeconds);
            }
            $this->locks->reset();
            $this->currentMission->reset();
            $prepared = $this->entityManager->find(ExamSession::class, $sessionId) ?? throw new \LogicException('The exam was just prepared.');
            $this->settlements->settle($prepared, $now, 'app:exam:settle');
            $said[] = \sprintf('%s préparée en %s%s', $session['title'], $class->getName(), null === $start ? ', en attente du départ' : ', démarrée il y a '.intdiv($session['started'], 60).' h et terminée');
        }

        return $said;
    }

    private static function toTheMinute(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTime((int) $moment->format('H'), (int) $moment->format('i'));
    }

    /**
     * The teacher's mission of that title on the template, created, its answer key played and recorded.
     *
     * @param DemoExamMission $row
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
     * @param DemoExamMission $row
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
        $this->context->within($copy, function () use ($mission, $copy, $row, $teacher, $now): void {
            foreach ($row['bank'] as $line) {
                $this->generate($copy, $line['label'], $line['account'], $line['vatRate'], $line['text'], $teacher);
            }
            $this->gestures->play($copy, $row['gestures'], $teacher, $now, $this->source->origin('exams'));
            $this->saveQueries($copy, $mission, $row, $row['queries'], [], $teacher, 'corrigé');
            $this->entityManager->flush();
        });
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /** « Générer l'écriture » on the line of the dossier's latest statement that bears this label. */
    private function generate(Dossier $dossier, string $label, string $account, ?string $vatRate, string $text, User|string $actor): void
    {
        $statement = $this->statements->findLatestFirst($dossier)[0] ?? throw new \LogicException('exams.yaml : le dossier n’a pas de relevé.');
        foreach ($statement->getLines() as $line) {
            if ($line->getLabel() === $label) {
                $this->pointings->generate($statement, (int) $line->getId(), $account, $vatRate, $text, $actor);

                return;
            }
        }
        throw new \InvalidArgumentException(\sprintf('exams.yaml : aucune ligne « %s » sur le dernier relevé.', $label));
    }

    /**
     * The session prepared as the teacher's screens would - every enrolled student a candidate, the
     * extra time written on the fiche first -, its copies made at once. Answers its id.
     *
     * @param DemoExam $exam
     */
    private function prepare(SchoolClass $class, User $teacher, Mission $mission, array $exam, string $key, ?\DateTimeImmutable $start, \DateTimeImmutable $preparedAt): int
    {
        $session = $exam['session'];
        $students = array_map(static fn ($enrolment): User => $enrolment->getStudent(), $this->enrolments->findByClass($class));
        foreach ($students as $student) {
            $percent = $session['extraTime'][$student->getLogin()] ?? null;
            if (null !== $percent) {
                $this->studentAssistance->setExtraTime($student, $percent, $teacher, $preparedAt);
            }
        }
        $this->entityManager->flush();
        $scheduled = $start ?? $preparedAt->modify('+1 day');
        $choices = new ExamChoices((int) $mission->getId(), $session['kind'], $session['title'], (string) $session['duration'], $scheduled->format('Y-m-d'), null === $start ? $session['time'] : $start->format('H:i'), null, [], $session['level'], $session['behaviour'], $session['documents'], $session['productions']);
        $prepared = $this->examSessions->prepare(ExamPlan::of($class, $students, $mission, $teacher, $choices, $preparedAt), $teacher, $preparedAt, $key);
        $id = (int) $prepared->getId();
        foreach ($this->copies->findPendingIds($prepared->getDistribution()) as $copyId) {
            $this->runner->make($copyId, $preparedAt);
        }
        $this->entityManager->clear();
        $this->currentMission->reset();

        return $id;
    }

    /**
     * The exam since its start, event by event in the order of their moments: each candidate's page
     * asking for its state (the waiting page three minutes before, then every `$presence` seconds until
     * their end), the cut and the time given back, the plays, the hand-in.
     *
     * @param DemoExam $exam
     */
    private function play(int $sessionId, array $exam, \DateTimeImmutable $start, int $presence): void
    {
        $file = $exam['session'];
        $session = $this->entityManager->find(ExamSession::class, $sessionId) ?? throw new \LogicException('The exam was just prepared.');
        $teacher = $session->getAuthor();
        $candidates = $this->candidates->findBySession($session);
        usort($candidates, static fn (ExamCandidate $a, ExamCandidate $b): int => strcmp($a->getStudent()->getSortName(), $b->getStudent()->getSortName()));
        $at = static fn (int $seconds): \DateTimeImmutable => $start->modify(($seconds < 0 ? '-' : '+').abs($seconds).' seconds');
        $cut = $file['cut'];
        $events = [];
        $events[] = [0, 0, fn () => $this->examSessions->start($session, null, $teacher, $start)];
        foreach ($candidates as $rank => $candidate) {
            $play = null;
            foreach ($file['plays'] as $one) {
                $play = $one['rank'] === $rank ? $one : $play;
            }
            $isCut = null !== $cut && $candidate->getStudent()->getLogin() === $cut['login'];
            $granted = $file['duration'] + (int) ceil($file['duration'] * $candidate->getExtraTimePercent() / 100) + ($isCut ? $cut['given'] : 0);
            $end = 60 * (null !== $play && null !== $play['submit'] ? $play['submit'] : $granted);
            $seen = [-180];
            for ($second = 0; $second < $end; $second += $presence) {
                if (!$isCut || $second <= 60 * $cut['at'] || $second >= 60 * ($cut['at'] + $cut['minutes'])) {
                    $seen[] = $second;
                }
            }
            if ($isCut) {
                $seen[] = 60 * $cut['at'];
                $seen[] = 60 * ($cut['at'] + $cut['minutes']);
                $events[] = [60 * ($cut['at'] + $cut['minutes'] + 1), 1, fn () => $this->examSessions->extend($candidate, $cut['given'], $cut['reason'], $teacher, $at(60 * ($cut['at'] + $cut['minutes'] + 1)))];
            }
            foreach (array_unique($seen) as $second) {
                $events[] = [$second, 2, function () use ($candidate, $at, $second): void {
                    $this->entityManager->refresh($candidate);
                    $this->examCandidates->notePresence($candidate, $at($second));
                }];
            }
            if (null !== $play) {
                $events[] = [60 * $play['at'], 3, fn () => $this->playGestures($candidate, $exam['mission'], $play['bank'], $play['queries'], $play['saved'])];
                if (null !== $play['submit']) {
                    $events[] = [60 * $play['submit'], 4, fn () => $this->examCandidates->submit($candidate, $candidate->getStudent(), $at(60 * (int) $play['submit']))];
                }
            }
        }
        usort($events, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        foreach ($events as [, , $event]) {
            $event();
        }
        $this->entityManager->flush();
    }

    /**
     * A candidate's gestures in their dossier: the answer's statement lines entered (`$bank`), then the
     * queries saved, each with the result their browser would have printed.
     *
     * @param DemoExamMission       $row
     * @param array<string, string> $queries by the file's task key
     * @param array<string, string> $saved   by title, joined to no task
     */
    private function playGestures(ExamCandidate $candidate, array $row, bool $bank, array $queries, array $saved): void
    {
        $dossier = $candidate->getDossier() ?? throw new \LogicException('A candidate who started has their copy.');
        $mission = $candidate->getSession()->getMission();
        $this->context->within($dossier, function () use ($dossier, $mission, $row, $bank, $queries, $saved, $candidate): void {
            foreach ($bank ? $row['bank'] : [] as $line) {
                $this->generate($dossier, $line['label'], $line['account'], $line['vatRate'], $line['text'], $candidate->getStudent());
            }
            $this->saveQueries($dossier, $mission, $row, $queries, $saved, $candidate->getStudent(), $candidate->getStudent()->getLogin());
            $this->entityManager->flush();
        });
    }

    /**
     * Saves each query on the dossier's base with its result, joined to its task (the file's task keys
     * turned into the mission's: MissionSheet gives each task a key of its own, read by the tasks' order).
     *
     * @param DemoExamMission       $row
     * @param array<string, string> $queries by the file's task key
     * @param array<string, string> $saved   by title, joined to no task
     */
    private function saveQueries(Dossier $dossier, Mission $mission, array $row, array $queries, array $saved, User|string $actor, string $who): void
    {
        $tasks = [];
        foreach ($mission->getTasks() as $rank => $task) {
            $tasks[$row['tasks'][$rank]['key'] ?? ''] = $task;
        }
        $toSave = [];
        foreach ($queries as $fileKey => $text) {
            $task = $tasks[$fileKey] ?? throw new \LogicException('No task '.$fileKey.' in '.$row['title'].'.');
            $toSave[] = [$task['title'], $text, $task['key']];
        }
        foreach ($saved as $title => $text) {
            $toSave[] = [$title, $text, ''];
        }
        if ([] === $toSave) {
            return;
        }
        $path = $this->databases->write($dossier);
        try {
            foreach ($toSave as [$title, $text, $taskKey]) {
                $result = $this->sqlQueries->save($dossier, null, $title, $text, SqlDatabaseFile::run($path, $text)->toArray(), $taskKey, $actor);
                if ([] !== $result['errors']) {
                    throw new \InvalidArgumentException(\sprintf('exams.yaml : %s, %s, %s : %s', $row['title'], $who, $title, implode(' ', $result['errors'])));
                }
            }
        } finally {
            @unlink($path);
        }
    }
}
