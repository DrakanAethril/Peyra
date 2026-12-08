<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Payroll\Employee;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Payroll\Employee\EmployeeDraft;
use App\Service\Payroll\Employee\EmployeeSheet;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Exit\EmployeeExits;
use App\Service\Payroll\Exit\ExitDraft;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipElementFields;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipElementsRules;
use App\Service\Payroll\Payslip\SickPayProposals;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Payroll\Statement\PayrollEntries;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Payroll\Statement\PayrollStatementsReader;
use App\Service\Shared\Assistance\Assistance;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The payroll missions of the demonstration (step 9A.14, `fixtures/demo/payroll_missions.yaml`, DemoPayrollMissionFile),
 * given to a distribution of a template in development: each created in the name of the distribution's author through
 * the mission's own door, its answer key's copy moved to the mission's date and played - each gesture through the door
 * its screen uses: the fiche (EmployeeSheet), « Fin de contrat » (EmployeeExits), the « Éléments du mois » card read by
 * its own rules then « Calculer » and « Valider » (PayslipBook), « Clore le mois » (PayslipBook, PayrollPosting) and
 * « Passer l'écriture au brouillard » (PayrollPosting) - and recorded; then the distribution's dossiers moved to that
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
        private AssistanceLevels $levels,
        private EmployeeSheet $employees,
        private EmployeeRepository $employeeRepository,
        private EmployeeExits $exits,
        private PayslipBook $book,
        private PayrollPosting $posting,
        private PayrollStatementsReader $statements,
        private SickPayProposals $sickPay,
        #[Autowire('%kernel.project_dir%/fixtures/demo/payroll_missions.yaml')]
        private string $path,
    ) {
    }

    /** The demonstration's file, `fixtures/demo/payroll_missions.yaml`. */
    public function file(): DemoPayrollMissionFile
    {
        return DemoPayrollMissionFile::read($this->path);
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
                    $this->context->within($dossier, function () use ($dossier, $row, $teacher): void {
                        $this->gestures($dossier, $row['setup'], $teacher);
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
                $this->context->within($dossier, function () use ($dossier, $student, $play, $mission, $row): void {
                    $this->gestures($dossier, $play['gestures'], $student);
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
     * The gestures of an answer or a play, in the file's order, inside the dossier's context; a refusal of a door is
     * thrown with the gesture and what the screen would have said.
     *
     * @param list<PayrollGesture> $gestures
     */
    public function gestures(Dossier $dossier, array $gestures, User $actor): void
    {
        $assistance = Assistance::at($this->levels->for($dossier));
        foreach ($gestures as $gesture) {
            match ($gesture['kind']) {
                'hire' => $this->hire($dossier, $gesture['drafts'], $assistance, $actor),
                'terms' => $this->terms($dossier, $gesture, $actor),
                'exit' => $this->leave($dossier, $gesture['number'], $gesture['draft'], $actor),
                'payroll_month' => $this->month($dossier, $gesture, $assistance, $actor),
            };
            $this->entityManager->flush();
        }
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
        $mission = $this->sheet->create($template, $row['title'], $teacher, $now);
        $this->sheet->describe($mission, $row['title'], $row['statement'], array_map(static fn ($module): string => $module->value, $row['modules']), $teacher);
        $this->sheet->setTasks($mission, $row['tasks'], $teacher);
        $this->sheet->aimAt($mission, $row['activities'], $teacher);
        $this->sheet->settle($mission, $row['level'], $row['behaviour'], false, $teacher);
        $copy = $this->answerKeys->play($mission, $teacher, $now);
        $this->dates->move($copy, $row['date'], $teacher, $now);
        $this->entityManager->flush();
        if ([] !== $row['setup']) {
            $this->context->within($copy, fn () => $this->gestures($copy, $row['setup'], $teacher));
            $this->answerKeys->rebase($mission);
        }
        $this->context->within($copy, fn () => $this->gestures($copy, $row['answer'], $teacher));
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /**
     * « Nouveau salarié », then each later terms on the fiche, as EmployeeController checks them at the mission's level.
     *
     * @param list<EmployeeDraft> $drafts
     */
    private function hire(Dossier $dossier, array $drafts, Assistance $assistance, User $actor): void
    {
        $employee = null;
        foreach ($drafts as $typed) {
            $draft = clone $typed;
            $fields = $this->employees->check($draft, $dossier, $employee, null === $employee && $assistance->requiresHiringDeclarationFields(), $assistance->refusesAgreementFaults())
                ?? throw $this->refused('hire '.$draft->registrationNumber, $draft->errors);
            if (null === $employee) {
                $employee = $this->employees->create($dossier, $fields, $actor);
            } else {
                $this->employees->update($employee, $fields, $actor);
            }
            $this->entityManager->flush();
        }
    }

    /**
     * A later row of the conditions, as the fiche saves it: the row in force on the day, its salary (and level) changed.
     *
     * @param PayrollTerms $row
     */
    private function terms(Dossier $dossier, array $row, User $actor): void
    {
        $employee = $this->employeeRepository->findOneByNumber($dossier, $row['number']) ?? throw $this->refused('terms '.$row['number'], ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = EmployeeDraft::of($employee, $employee->termsAt($row['from']));
        $draft->termsFrom = $row['from']->format('Y-m-d');
        $draft->baseSalary = $row['salary']->cents;
        $draft->agreementLevel = $row['level'] ?? $draft->agreementLevel;
        $fields = $this->employees->check($draft, $dossier, $employee)
            ?? throw $this->refused('terms '.$row['number'], $draft->errors);
        $this->employees->update($employee, $fields, $actor);
    }

    /** « Fin de contrat », saved (F10). */
    private function leave(Dossier $dossier, string $number, ExitDraft $typed, User $actor): void
    {
        $employee = $this->employeeRepository->findOneByNumber($dossier, $number) ?? throw $this->refused('exit '.$number, ['number' => 'Aucun salarié ne porte ce matricule.']);
        $draft = clone $typed;
        $fields = $this->exits->check($draft, $employee) ?? throw $this->refused('exit '.$number, $draft->errors);
        $refusal = $this->exits->refusal($employee, $fields);
        if (null !== $refusal) {
            throw $this->refused('exit '.$number, ['exitOn' => $refusal]);
        }
        $this->exits->record($employee, $fields, $actor);
    }

    /**
     * The month of pay open: each payslip's card read by its rules, calculated and validated at the mission's level, the
     * month closed, then its entry passed to the brouillard - by the closing itself under « Comptabiliser ».
     *
     * @param PayrollMonth $gesture
     */
    private function month(Dossier $dossier, array $gesture, Assistance $assistance, User $actor): void
    {
        $month = $this->book->month($dossier);
        $where = 'payroll_month '.$gesture['month']->format('Y-m');
        if ($month != $gesture['month']) {
            throw $this->refused($where, ['month' => 'Le mois de paie ouvert est '.$month->format('Y-m').'.']);
        }
        $plan = $this->book->plan($dossier);
        $employees = $this->book->employeesOf($dossier, $month);
        $paid = array_map(static fn ($employee): string => $employee->getRegistrationNumber(), $employees);
        $strangers = array_diff(array_keys($gesture['typed'] + $gesture['removed']), $paid);
        if ([] !== $strangers) {
            throw $this->refused($where, ['elements' => 'Ce mois ne paie pas '.implode(', ', $strangers).'.']);
        }
        foreach ($employees as $employee) {
            $number = $employee->getRegistrationNumber();
            $last = PayslipBook::lastEntries($employee, $month, $plan);
            $fields = PayslipElementFields::of($plan, $last);
            $typed = $gesture['typed'][$number] ?? [];
            $offered = array_map(static fn ($field): string => $field->key(), $fields);
            foreach (array_keys($typed) as $key) {
                if (1 === preg_match('/^(quantity|amount|rate)\./', $key) && !\in_array($key, $offered, true)) {
                    throw $this->refused($where.' '.$number, [$key => 'La carte « Éléments du mois » n’a pas ce champ.']);
                }
            }
            $read = PayslipElementsRules::read($fields, PayslipElementFields::takesPaidLeave($plan), $typed, $last);
            if (null === $read['elements']) {
                throw $this->refused($where.' '.$number, $read['errors']);
            }
            $elements = $read['elements'];
            if (\in_array($number, $gesture['propose'], true)) {
                $elements = $this->proposed($employee, $month, $elements, $plan, $where.' '.$number);
            }
            $calculation = $this->book->calculate($employee, $month, $elements, $plan, new PayslipAdjustments($gesture['removed'][$number] ?? []));
            if (null !== $calculation['refusal']) {
                throw $this->refused($where.' '.$number, ['calculation' => $calculation['refusal']]);
            }
            $payslip = $this->book->record($employee, $month, $elements, new PayslipAdjustments($gesture['removed'][$number] ?? []));
            $this->entityManager->flush();
            $refusal = $this->book->validate($payslip, $actor, $assistance);
            if (null !== $refusal) {
                throw $this->refused($where.' '.$number, ['validation' => $refusal]);
            }
            $this->entityManager->flush();
        }
        $refusal = $this->book->close($dossier, $actor);
        if (null !== $refusal) {
            throw $this->refused($where, ['close' => $refusal]);
        }
        $this->entityManager->flush();
        $statements = $this->statements->of($dossier, $month);
        $this->posting->monthClosed($dossier, $statements, $actor);
        if ($gesture['post'] && [] === $this->posting->standing($dossier, PayrollEntries::monthDocument($month))) {
            $check = $this->posting->post($dossier, $statements, $actor);
            if (!$check->isWritable()) {
                throw $this->refused($where, $check->errors);
            }
        }
    }

    /**
     * « Proposer le maintien » of the « Absences » card, as PayslipsController answers it: the hours of the sick pay
     * rubriques filled from the arrest the card carries, what was typed beside them (the IJSS) kept.
     *
     * @param list<PayrollItemSpec> $plan
     */
    private function proposed(Employee $employee, \DateTimeImmutable $month, PayslipElements $elements, array $plan, string $where): PayslipElements
    {
        if (null === $elements->sickLeave) {
            throw $this->refused($where, ['sickLeave' => 'Le premier et le dernier jour de l’arrêt sont à saisir pour proposer le maintien.']);
        }
        try {
            $proposal = $this->sickPay->propose($employee, $month, $elements->sickLeave);
        } catch (\LogicException $error) {
            throw $this->refused($where, ['sickLeave' => $error->getMessage()]);
        }
        $filled = SickPayProposals::hoursByCode($proposal['month'], $plan);
        if ([] !== $filled['missing']) {
            throw $this->refused($where, ['sickLeave' => 'Le plan de paie n’a pas de rubrique pour une période du maintien.']);
        }

        return $elements->withSickPayHours($filled['codes'], $filled['hours']);
    }

    /** @param array<array-key, string> $errors */
    private function refused(string $gesture, array $errors): \InvalidArgumentException
    {
        $said = [];
        foreach ($errors as $field => $error) {
            $said[] = $field.' : '.$error;
        }

        return new \InvalidArgumentException('payroll_missions.yaml : '.$gesture.' : '.implode(' ; ', $said));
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
