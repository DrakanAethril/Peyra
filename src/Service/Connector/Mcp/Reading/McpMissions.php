<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Entity\Dossier\Distribution;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\DistributionCopyState;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Exam\ExamSessionRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionRepository;
use App\Security\Voter\MissionVoter;
use App\Service\Connector\Mcp\McpToolException;
use App\Service\Mission\AnswerKey\AnswerKeySummary;
use App\Service\Mission\AnswerKey\MissionSetups;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * What the connector reads of a teacher's missions (conception § 17.13.1, step 10.16a), through the screens' rules: a
 * mission is its author's alone (MissionVoter, Bibliothèque › Missions lists the same), its gift to an exam is never
 * read, a student's name never crosses. `get()` hands the mission as its document
 * wrote it - a mission built in `peyra-dossier/1` keeps its document whole - and its answer key as the Corrigé tab
 * shows it (AnswerKeySummary).
 */
final readonly class McpMissions
{
    public function __construct(
        private MissionRepository $missions,
        private MissionAssignmentRepository $assignments,
        private DistributionCopyRepository $copies,
        private ExamSessionRepository $exams,
        private AuthorizationCheckerInterface $authorization,
        private AnswerKeySummary $answerKeys,
        private MissionSetups $setups,
        private McpLinks $links,
    ) {
    }

    /**
     * A mission of the teacher's own (an exam's subject is a mission of the library: only its gift to the exam is
     * left unread).
     *
     * @throws McpToolException
     */
    public function mission(int $id): Mission
    {
        $mission = $this->missions->find($id);
        if (!$mission instanceof Mission || !$this->authorization->isGranted(MissionVoter::EDIT, $mission)) {
            throw new McpToolException('Mission introuvable : donne le `missionId` d’une de tes missions (`mission_list`).');
        }

        return $mission;
    }

    /**
     * `mission_list`: the teacher's missions, on one template or all.
     *
     * @return array<string, mixed>
     */
    public function list(User $teacher, ?int $templateId): array
    {
        $rows = [];
        foreach ($this->missions->findByAuthor($teacher) as $mission) {
            $template = $mission->getTemplate();
            if (null !== $templateId && $template?->getId() !== $templateId) {
                continue;
            }
            $answerKey = $this->answerKeys->of($mission);
            $rows[] = [
                'missionId' => $mission->getId(),
                'title' => $mission->getTitle(),
                'templateId' => $template?->getId(),
                'template' => $template?->getLibraryTitle(),
                'built' => null !== $mission->getBuilt(),
                'answerKey' => $answerKey['state'],
                'givenTo' => array_map(static fn (MissionAssignment $one): array => [
                    'assignmentId' => $one->getId(),
                    'distributionId' => $one->getDistribution()->getId(),
                    'class' => $one->getDistribution()->getSchoolClass()->getName(),
                    'dueAt' => $one->getDueAt()->format(\DATE_ATOM),
                ], $this->given($mission)),
            ];
        }

        return ['missions' => $rows, 'count' => \count($rows)];
    }

    /**
     * `mission_get`: the mission as its document wrote it, its answer key, where it is given.
     *
     * @return array<string, mixed>
     */
    public function get(Mission $mission): array
    {
        $template = $mission->getTemplate();
        $built = $mission->getBuilt();

        return [
            'missionId' => $mission->getId(),
            'templateId' => $template?->getId(),
            'template' => $template?->getLibraryTitle(),
            'mission' => [
                'title' => $mission->getTitle(),
                'statement' => $mission->getStatement(),
                'level' => $mission->getAssistanceLevel()->value,
                'behaviour' => $mission->getBehaviour()->value,
                'modules' => $mission->getModules(),
                'activities' => $mission->getActivities(),
                'tasks' => $mission->getTasks(),
                'tool' => $mission->getTool()->value,
            ],
            'document' => $built['document'] ?? null,
            'documentNote' => null === $built
                ? 'Mission écrite à l’écran : pas de document au format, ni de `setup` ni de `answer` (le corrigé se lit dans `answerKey`).'
                : 'Le document tel que la construction l’a reçu ; ses repères (`{{…}}`) sont résolus dans `mission`.',
            'answerKey' => $this->answerKeys->of($mission),
            'givenTo' => array_map(static fn (MissionAssignment $one): array => [
                'assignmentId' => $one->getId(),
                'distributionId' => $one->getDistribution()->getId(),
                'class' => $one->getDistribution()->getSchoolClass()->getName(),
                'givenAt' => $one->getGivenAt()->format(\DATE_ATOM),
                'dueAt' => $one->getDueAt()->format(\DATE_ATOM),
            ], $this->given($mission)),
            'link' => $this->links->mission($mission),
        ];
    }

    /**
     * `mission_assign`'s récapitulatif: the class, the copies the gift reaches, the mission it replaces, the due date,
     * and what a built mission plays first in each dossier. No name.
     *
     * @return array<string, mixed>
     */
    public function assignRecap(Mission $mission, Distribution $distribution, \DateTimeImmutable $dueAt, ?MissionAssignment $current): array
    {
        $counts = $this->copies->countByState([$distribution])[(int) $distribution->getId()] ?? [];
        $written = $this->setups->written($mission);

        return [
            'mission' => ['missionId' => $mission->getId(), 'title' => $mission->getTitle()],
            'distribution' => ['distributionId' => $distribution->getId(), 'title' => $distribution->getTitle(), 'class' => $distribution->getSchoolClass()->getName()],
            'copies' => [
                'ready' => $counts[DistributionCopyState::Ready->value] ?? 0,
                'pending' => ($counts[DistributionCopyState::Waiting->value] ?? 0) + ($counts[DistributionCopyState::Copying->value] ?? 0),
                'failed' => $counts[DistributionCopyState::Failed->value] ?? 0,
            ],
            'replaces' => null === $current ? null : ['assignmentId' => $current->getId(), 'title' => $current->getMission()->getTitle()],
            'dueAt' => $dueAt->format(\DATE_ATOM),
            'dossierDate' => $written?->sheet->date('date')->format('Y-m-d'),
            'setupGestures' => null === $written ? 0 : \count($written->setup),
            'sentence' => \sprintf(
                'La mission « %s » sera donnée à « %s » (%s), à rendre le %s%s.',
                $mission->getTitle(),
                $distribution->getTitle(),
                $distribution->getSchoolClass()->getName(),
                $dueAt->format('d/m/Y à H:i'),
                null === $written ? '' : \sprintf(' ; les dossiers seront avancés au %s%s', $written->sheet->date('date')->format('d/m/Y'), [] === $written->setup ? '' : ' et la mise en place de la mission y sera jouée'),
            ),
        ];
    }

    /**
     * The due date a built mission proposes (its `due_days` from now, at 18:00), null for a mission written at the screen.
     */
    public function proposedDue(Mission $mission, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $days = $mission->getBuiltDueDays();

        return null === $days ? null : $now->modify('+'.$days.' days')->setTime(18, 0);
    }

    /** @return list<MissionAssignment> the mission's gifts, an exam's aside */
    private function given(Mission $mission): array
    {
        return array_values(array_filter($this->assignments->findByMission($mission), fn (MissionAssignment $one): bool => null === $this->exams->findOneByAssignment($one)));
    }
}
