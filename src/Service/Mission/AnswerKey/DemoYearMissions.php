<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Closing\InventoryWorkState;
use App\Repository\Accounting\EntryRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Consultation\Brouillard;
use App\Service\Accounting\Entry\AssistanceLevels;
use App\Service\Assets\FixedAssetPostings;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Dossier\Demo\DemoYearMissionFile;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Portal\PortalFault;
use App\Service\Tax\Corporate\CorporateTaxReturns;
use App\Service\Tax\Corporate\CorporateTaxWorkbench;
use App\Service\Tax\Portal\VatFilings;
use App\Service\Tax\Vat\VatReturns;
use App\Service\Tax\Vat\VatSettlements;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The two missions of lot 3 given to the distribution of the year's template in development (review 3.9,
 * `fixtures/demo/year_missions.yaml`): « TVA du mois », then « Travaux d'inventaire et clôture » - the
 * latest given being the one its dossiers play. Each is created in the name of the distribution's author
 * through the mission's own door, its answer key played in the answer key's copy by the gestures the file
 * names - each through the door its screen uses (VatReturns, VatSettlements and VatFilings; FixedAssetPostings;
 * InventoryWorks; CorporateTaxReturns; the Brouillard; Closings) - and recorded, then given; its first students
 * play their gestures the same way, tick the declared tasks and hand in. Beside AnswerKeys because it plays
 * answer keys (AnswerKeyStaysHomeTest); called by app:dev:dossiers only.
 *
 * @phpstan-import-type DemoYearMission from DemoYearMissionFile
 */
final readonly class DemoYearMissions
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
        private StudentMissions $studentMissions,
        private MissionProgressRepository $progresses,
        private MissionPlay $play,
        private RestoreRunner $restoreRunner,
        private CurrentMission $currentMission,
        private AssistanceLevels $levels,
        private VatReturns $vatReturns,
        private VatSettlements $vatSettlements,
        private VatFilings $vatFilings,
        private FixedAssetPostings $fixedAssets,
        private InventoryWorks $inventory,
        private CorporateTaxReturns $corporateTax,
        private Brouillard $brouillard,
        private EntryRepository $entries,
        private Closings $closings,
        #[Autowire('%kernel.project_dir%/fixtures/demo/year_missions.yaml')]
        private string $path,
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
        $rows = DemoYearMissionFile::read($this->path)->missions;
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
                    $this->gestures($dossier, $play['gestures'], $student, $now);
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

    /** Whether the distribution plays the file's missions already. */
    public function isGiven(Distribution $distribution): bool
    {
        $titles = array_map(static fn (array $row): string => $row['title'], DemoYearMissionFile::read($this->path)->missions);
        foreach ($this->assignmentRepository->findBy(['distribution' => $distribution]) as $assignment) {
            if (\in_array($assignment->getMission()->getTitle(), $titles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The gestures of an answer or a play, in the file's order, inside the dossier's context.
     *
     * @param list<string> $gestures
     */
    public function gestures(Dossier $dossier, array $gestures, User $actor, \DateTimeImmutable $now): void
    {
        foreach ($gestures as $gesture) {
            match ($gesture) {
                'vat' => $this->vat($dossier, $actor),
                'dotations' => $this->fail('dotations', $this->fixedAssets->postDotations($dossier, $actor)->errors),
                'inventory' => $this->inventory($dossier, $actor),
                'corporate_tax' => $this->corporateTax($dossier, $actor),
                'validate' => $this->validate($dossier, $actor),
                'close' => $this->close($dossier, $actor, $now),
                default => throw new \InvalidArgumentException('year_missions.yaml : geste inconnu : '.$gesture),
            };
            $this->entityManager->flush();
        }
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
        $this->context->within($copy, fn () => $this->gestures($copy, $row['answer'], $teacher, $now));
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /** The month of the dossier's date: its return prepared, its liquidation passed, then - once the month is over - filed and paid on the portal. */
    private function vat(Dossier $dossier, User $actor): void
    {
        $period = $this->vatReturns->period($dossier, $dossier->getDossierDate()->modify('first day of this month')) ?? throw new \LogicException('The month is a period of VAT.');
        $bench = $this->vatReturns->workbench($dossier, $period);
        $this->fail('vat', $this->vatReturns->record($dossier, $bench, $bench->computation->values, true, false, $actor));
        $bench = $this->vatReturns->workbench($dossier, $period);
        $liquidation = ($this->vatSettlements->liquidation($dossier, $bench) ?? throw new \LogicException('The prepared return proposes its liquidation.'))->entry ?? throw new \LogicException('The prepared return proposes its liquidation.');
        $check = $this->vatSettlements->record($dossier, $liquidation, $actor);
        $this->fail('vat', $check->posted ? [] : $check->errors);
        $this->entityManager->flush();
        // The portal takes a return once its period is over: December's, in January.
        if ($dossier->getDossierDate() <= $period->end) {
            return;
        }
        $filing = $this->vatFilings->file($dossier, $bench, $actor);
        if (\is_array($filing)) {
            $this->fail('vat', array_map(static fn (PortalFault $fault): string => $fault->motive, $filing));
        } else {
            $this->vatFilings->pay($dossier, $filing, $bench, $actor);
        }
    }

    /** Every cycle of the inventory with something to pass, through its assistant (the dotations apart). */
    private function inventory(Dossier $dossier, User $actor): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to inventory.');
        $calculates = Assistance::at($this->levels->for($dossier))->calculatesInventory(false);
        foreach ($this->inventory->board($dossier, $exercise, $calculates) as $row) {
            $kind = null === $row->kind ? null : InventoryWorkKind::tryFrom($row->kind);
            if (InventoryWorkState::ToPost === $row->state && null !== $kind && InventoryWorkKind::Reversals !== $kind) {
                $this->fail('inventory '.$kind->value, $this->inventory->post($dossier, $exercise, $kind, $actor)->errors);
            }
        }
    }

    private function corporateTax(Dossier $dossier, User $actor): void
    {
        $exercise = $this->corporateTax->exercise($dossier) ?? throw new \LogicException('An exercise for the corporate tax.');
        $prefill = Assistance::at($this->levels->for($dossier))->prefillsTaxResult();
        $bench = $this->typeTaxResult($dossier, $exercise, $prefill, $actor);
        $proposal = $this->corporateTax->taxProposal($dossier, $bench) ?? throw new \LogicException('The tax of the exercise is proposed.');
        $this->fail('corporate_tax', $this->corporateTax->post($dossier, $proposal, $actor)->errors);
        $this->entityManager->flush();
        // As a next request would: the books changed under the memoised workbench.
        $this->corporateTax->reset();
        // The tax passed, the profit (WA) and the tax reintegrated (I7) are typed again.
        $this->typeTaxResult($dossier, $exercise, $prefill, $actor);
    }

    /**
     * The 2058-A as the student reads it in the books: where the level leaves it to them, they type each
     * line the books give (review 3.9: the tax was posted beside an empty 2058-A, XN at 0).
     */
    private function typeTaxResult(Dossier $dossier, Exercise $exercise, bool $prefill, User $actor): CorporateTaxWorkbench
    {
        $bench = $this->corporateTax->workbench($dossier, $exercise, $prefill) ?? throw new \LogicException('The corporate tax reads the statements.');
        if ($prefill) {
            return $bench;
        }
        $amounts = [];
        foreach ($bench->books as $code => $book) {
            $amounts[$code] = (string) $book->euros();
        }
        $this->fail('corporate_tax', $this->corporateTax->save($dossier, $bench, $amounts, [], [], $actor));
        $this->entityManager->flush();
        $this->corporateTax->reset();

        return $this->corporateTax->workbench($dossier, $exercise, false) ?? throw new \LogicException('The corporate tax reads the statements.');
    }

    /** « Valider le brouillard », every draft ticked, through the screen's door; one held back is a fault. */
    private function validate(Dossier $dossier, User $actor): void
    {
        $outcome = $this->brouillard->validate($dossier, array_map(static fn ($entry): int => (int) $entry->getId(), $this->entries->findDrafts()), $actor);
        $this->fail('validate', array_values(array_filter([$outcome->fault, $outcome->held > 0 ? $outcome->held.' écriture(s) retenue(s) au brouillard.' : null])));
    }

    private function close(Dossier $dossier, User $actor, \DateTimeImmutable $now): void
    {
        $exercise = $this->inventory->exercise($dossier) ?? throw new \LogicException('An exercise to close.');
        $this->closings->closeExercise($dossier, $exercise, $actor, Assistance::at($this->levels->for($dossier)), $now);
    }

    /** @param array<array-key, string> $errors */
    private function fail(string $gesture, array $errors): void
    {
        if ([] !== $errors) {
            throw new \InvalidArgumentException('year_missions.yaml : '.$gesture.' : '.implode(' ', $errors));
        }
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
