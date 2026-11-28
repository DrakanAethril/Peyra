<?php

declare(strict_types=1);

namespace App\Service\Mission\AnswerKey;

use App\Entity\Document\Document;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Document\AnomalyNature;
use App\Enum\Document\AnomalyOutcome;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Document\DocumentRepository;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionRepository;
use App\Service\Document\PieceAnomaly;
use App\Service\Document\Preparation\PiecePreparation;
use App\Service\Document\Preparation\SlippedError;
use App\Service\Document\Preparation\SlippedErrors;
use App\Service\Document\Processing\PieceProcessing;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Dossier\Demo\DemoMissionFile;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The mission of lot 2 given to the demonstration's distributions in development (review 2.12b,
 * `fixtures/demo/mission.yaml`), so that the live follow-up and the compared correction show on
 * data: created in the name of the class's first teacher through the mission's own door, played in
 * the answer key's dossier - the right entry of every pièce of April, the doublon set aside - and
 * recorded, the distribution's dossiers moved to the mission's date, then given; and three
 * students made to play it - the first well and handing in, the second taking every proposal as it
 * comes and handing in, the third halfway. It lives beside AnswerKeys because it reads the right
 * entry of each pièce to play it (AnswerKeyStaysHomeTest); called by app:dev:dossiers only, through
 * the doors a teacher's and a student's screens use.
 */
final readonly class DemoMission
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MissionRepository $missions,
        private MissionSheet $sheet,
        private AnswerKeys $answerKeys,
        private MissionAssignments $assignments,
        private MissionAssignmentRepository $assignmentRepository,
        private Distributions $distributions,
        private DistributionCopyRepository $copies,
        private DossierDates $dates,
        private DossierContext $context,
        private DocumentRepository $documents,
        private PiecePreparation $preparation,
        private PieceProcessing $processing,
        private StudentMissions $studentMissions,
        private MissionProgressRepository $progresses,
        private MissionPlay $play,
        private RestoreRunner $restoreRunner,
        private AnswerKeyStatus $status,
        #[Autowire('%kernel.project_dir%/fixtures/demo/mission.yaml')]
        private string $path,
    ) {
    }

    /**
     * Gives the mission to the distribution (already given: nothing), its author's own mission
     * made first if missing; `$played` asks for the three students' play. Answers the mission.
     */
    public function give(Distribution $distribution, bool $played, \DateTimeImmutable $now): Mission
    {
        $file = DemoMissionFile::read($this->path);
        $teacher = $distribution->getAuthor() ?? throw new \LogicException('A distribution of the demonstration has its author.');
        $mission = $this->missionOf($distribution->getTemplate() ?? throw new \LogicException('The distribution keeps its template.'), $teacher, $file, $now);
        if (null !== $this->assignmentRepository->findOneFor($mission, $distribution)) {
            return $mission;
        }
        $this->distributions->moveDate($distribution, $file->date, $teacher, $now, static fn (): bool => true);
        $assignment = $this->assignments->give($mission, $distribution, $now->modify('+'.$file->dueDays.' days'), $teacher, $now);
        if (!$played) {
            return $mission;
        }
        $dossiers = [];
        foreach ($this->copies->findByDistribution($distribution) as $copy) {
            if (null !== $copy->getDossier() && null !== $copy->getStudent()) {
                $dossiers[] = [$copy->getDossier(), $copy->getStudent()];
            }
        }
        usort($dossiers, static fn (array $a, array $b): int => strcmp($a[1]->getSortName(), $b[1]->getSortName()));
        foreach (array_slice($dossiers, 0, 3) as $rank => [$dossier, $student]) {
            $this->playAs($dossier, $student, $rank);
            $progress = $this->progresses->findOneFor($assignment, $dossier);
            $tasks = $this->context->within($dossier, fn (): array => $this->play->tasks($assignment, $dossier, $progress));
            $this->studentMissions->noteActivity($assignment, $dossier, \count(array_filter($tasks, static fn (array $task): bool => $task['done'])), $now->modify('-'.(20 * ($rank + 1)).' minutes'));
            if ($rank < 2) {
                $point = $this->studentMissions->submit($dossier, $student, $now);
                $this->restoreRunner->preparePoint((int) $point->getId(), $now);
            }
        }

        return $mission;
    }

    /** Whether the distribution already plays a mission. */
    public function isGiven(Distribution $distribution): bool
    {
        return [] !== $this->assignmentRepository->findBy(['distribution' => $distribution]);
    }

    /** The teacher's mission of that title on the template, created, its answer key played and recorded. */
    private function missionOf(Dossier $template, User $teacher, DemoMissionFile $file, \DateTimeImmutable $now): Mission
    {
        foreach ($this->missions->findByAuthor($teacher) as $mission) {
            if ($mission->getTitle() === $file->title && $mission->getTemplate() === $template && $this->status->isRecorded($mission)) {
                return $mission;
            }
        }
        $mission = $this->sheet->create($template, $file->title, $teacher, $now);
        $this->sheet->describe($mission, $file->title, $file->statement, array_map(static fn ($module): string => $module->value, $file->modules), $teacher);
        $this->sheet->setTasks($mission, $file->tasks, $teacher);
        $this->sheet->aimAt($mission, $file->activities, $teacher);
        $this->sheet->settle($mission, $file->level, $file->behaviour, false, $teacher);
        $copy = $this->answerKeys->play($mission, $teacher, $now);
        $this->dates->move($copy, $file->date, $teacher, $now);
        $this->entityManager->flush();
        $this->context->within($copy, function () use ($copy, $teacher): void {
            foreach ($this->missionPieces($copy) as $document) {
                if ($this->isSecondArrival($document)) {
                    $this->reject($document, $teacher);
                } else {
                    $this->post($document, $this->preparation->answerKey($document)->proposal, $teacher);
                }
            }
        });
        $this->answerKeys->record($mission, $teacher, $now);

        return $mission;
    }

    /**
     * A student's play: rank 0 sets the doublon aside, reports the misread rate and posts each
     * pièce's right entry; rank 1 posts every proposal as it comes, the doublon included; rank 2
     * posts the first two pièces as they come.
     */
    private function playAs(Dossier $dossier, User $student, int $rank): void
    {
        $this->context->within($dossier, function () use ($dossier, $student, $rank): void {
            $pieces = $this->missionPieces($dossier);
            foreach ($pieces as $index => $document) {
                if (2 === $rank && $index >= 2) {
                    break;
                }
                if (0 === $rank && $this->isSecondArrival($document)) {
                    $this->reject($document, $student);
                    continue;
                }
                if (0 === $rank && [] !== array_filter($this->preparation->answerKey($document)->errors, static fn (SlippedError $error): bool => SlippedErrors::isReadingTarget($error->target))) {
                    $this->processing->reportAnomaly($document, new PieceAnomaly(AnomalyNature::Miscalculation, 'La pièce ne dit pas ce que la proposition reprend : corrigé avant l’enregistrement.', AnomalyOutcome::PostWithReserve, $dossier->getDossierDate()), $student);
                    $this->entityManager->flush();
                }
                $proposal = 0 === $rank ? $this->preparation->answerKey($document)->proposal : PieceProposal::fromArray($document->getProposal() ?? []);
                $this->post($document, $proposal, $student);
            }
            if (0 === $rank) {
                foreach ($this->assignmentRepository->findCurrentFor($dossier)?->getMission()->getTasks() ?? [] as $task) {
                    if (MissionTaskCheck::Declared->value === $task['check']) {
                        $this->studentMissions->declare($dossier, $task['key'], true, $student);
                    }
                }
            }
        });
    }

    /**
     * The pièces of April the mission is played on, in their order of arrival.
     *
     * @return list<Document>
     */
    private function missionPieces(Dossier $dossier): array
    {
        $numbers = array_map(static fn (array $piece): string => $piece['order']->number, DemoMissionFile::read($this->path)->pieces);
        $pieces = array_values(array_filter($this->documents->findByDossier($dossier), static fn (Document $document): bool => \in_array($document->getNumber(), $numbers, true)));
        usort($pieces, static fn (Document $a, Document $b): int => [$a->getReceivedOn(), $a->getId()] <=> [$b->getReceivedOn(), $b->getId()]);

        return $pieces;
    }

    private function isSecondArrival(Document $document): bool
    {
        return null !== $document->getDuplicateOf();
    }

    private function reject(Document $document, User $actor): void
    {
        $this->processing->reportAnomaly($document, new PieceAnomaly(AnomalyNature::Duplicate, 'Même facture que celle arrivée la veille.', AnomalyOutcome::Reject, $document->getDossier()->getDossierDate()), $actor);
        $this->entityManager->flush();
    }

    private function post(Document $document, ?PieceProposal $entry, User $actor): void
    {
        $check = null === $entry ? null : $this->processing->post($document, $entry, $actor);
        if (null === $check || !$check->posted) {
            throw new \LogicException(\sprintf('La pièce %s ne s’enregistre pas : %s', (string) $document->getNumber(), implode(' ', $check->errors ?? ['aucune écriture proposée.'])));
        }
    }
}
