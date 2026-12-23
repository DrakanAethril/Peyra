<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Entity\Accounting\PendingEntry;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionProgress;
use App\Enum\Document\DocumentState;
use App\Enum\Mission\FollowState;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Dossier\DistributionCopyRepository;
use App\Repository\Identity\UserRepository;
use App\Repository\Mission\MissionCommentRepository;
use App\Repository\Mission\MissionPreparationRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\Play\MissionDetections;
use App\Service\Mission\Play\MissionTaskStates;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The class's board for a mission (step 2.10; maquette 6, design-ux.md § 4.10): one row per dossier
 * the distribution made - its student, or its group -, where each task stands (MissionTaskStates over
 * the declared tasks and the detections, read for all the dossiers at once), the last activity, the
 * alerts (entries left unbalanced in the pending work, pièces discarded, « bloqué depuis N min »,
 * handed in) and the teacher's comments; the whole class, in name order, a fixed number of queries.
 * The real times read here are audit (design-ux.md E10), never a business calculation. A mission
 * played on Sage (step 8.7) detects no activity - the work is done in Sage, not in the copy -: never
 * « bloqué »; its deposit says where a copy stands.
 */
final readonly class MissionFollowBoard
{
    public function __construct(
        private DistributionCopyRepository $copies,
        private UserRepository $users,
        private MissionProgressRepository $progresses,
        private MissionCommentRepository $comments,
        private MissionPreparationRepository $preparations,
        private MissionDetections $detections,
        private DossierContext $context,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function read(MissionAssignment $assignment, \DateTimeImmutable $now): MissionFollowView
    {
        $holders = [];
        $memberIds = [];
        foreach ($this->copies->findByDistribution($assignment->getDistribution()) as $copy) {
            $dossier = $copy->getDossier();
            if (null === $dossier) {
                continue;
            }
            $holders[] = ['dossier' => $dossier, 'student' => $copy->getStudent(), 'group' => $copy->getGroupName(), 'members' => $copy->studentIds()];
            if (null === $copy->getStudent()) {
                array_push($memberIds, ...$copy->studentIds());
            }
        }
        $members = [];
        foreach ([] === $memberIds ? [] : $this->users->findBy(['id' => array_values(array_unique($memberIds))]) as $user) {
            $members[(int) $user->getId()] = $user;
        }
        $dossiers = array_map(static fn (array $holder): Dossier => $holder['dossier'], $holders);
        $progress = [];
        foreach ($this->progresses->findBy(['assignment' => $assignment]) as $one) {
            $progress[(int) $one->getDossier()->getId()] = $one;
        }
        $preparing = [];
        foreach ($this->preparations->findByAssignment($assignment) as $preparation) {
            if ($preparation->getState()->isPending()) {
                $preparing[(int) $preparation->getDossier()->getId()] = true;
            }
        }
        $tasks = $assignment->getMission()->getTasks();
        $checks = array_values(array_unique(array_map(static fn (array $task): string => $task['check'], $tasks)));
        [$detected, $unbalanced, $discarded] = [] === $dossiers ? [[], [], []] : $this->context->across($dossiers, fn (): array => [
            $this->detections->forDossiers($dossiers, array_map(MissionTaskCheck::from(...), $checks)),
            $this->unbalanced($dossiers),
            $this->discarded($dossiers),
        ]);
        $comments = $this->comments->countByDossier($assignment);
        $onSage = $assignment->getMission()->isOnSage();

        $rows = [];
        foreach ($holders as $holder) {
            $dossier = $holder['dossier'];
            $id = (int) $dossier->getId();
            $row = $progress[$id] ?? null;
            $states = MissionTaskStates::of($tasks, $row?->getDeclaredTasks() ?? [], $detected[$id] ?? []);
            $done = \count(array_filter($states, static fn (array $task): bool => $task['done']));
            $blocked = $onSage ? null : MissionActivity::blockedMinutes($row?->getLastActiveAt(), $row?->getActiveSince(), $row?->getProgressedAt(), self::finished($row, $done, \count($states)), $now);
            $names = null === $holder['student']
                ? array_map(static fn (int $member): string => isset($members[$member]) ? $members[$member]->getSortName() : '?', $holder['members'])
                : [];
            $rows[] = new MissionFollowRow(
                $dossier,
                $holder['student']?->getSortName() ?? (string) $holder['group'],
                $holder['student']?->getDisplayName() ?? (string) $holder['group'],
                $names,
                $states,
                $done,
                $row?->getLastActiveAt() ?? $dossier->getLastVisitedAt(),
                isset($preparing[$id]) ? FollowState::Preparing : self::state($row, $blocked),
                $blocked,
                $unbalanced[$id] ?? 0,
                $discarded[$id] ?? 0,
                $row?->getSubmittedAt(),
                null !== $row?->getSubmittedAt() && $row->getSubmittedAt() > $assignment->getDueAt(),
                $comments[$id] ?? 0,
            );
        }
        usort($rows, static fn (MissionFollowRow $a, MissionFollowRow $b): int => strcmp($a->sortName, $b->sortName));

        return new MissionFollowView($assignment, $rows);
    }

    private static function finished(?MissionProgress $progress, int $done, int $total): bool
    {
        return (null !== $progress && $progress->isSubmitted()) || ($total > 0 && $done === $total);
    }

    private static function state(?MissionProgress $progress, ?int $blocked): FollowState
    {
        return match (true) {
            null !== $progress && $progress->isSubmitted() => FollowState::Submitted,
            null !== $blocked => FollowState::Blocked,
            null === $progress?->getLastActiveAt() => FollowState::NotStarted,
            default => FollowState::InProgress,
        };
    }

    /**
     * The entries left unbalanced in the students' pending work, by dossier (a teacher's own pending
     * work in a student's dossier is not the student's).
     *
     * @param list<Dossier> $dossiers
     *
     * @return array<int, int>
     */
    private function unbalanced(array $dossiers): array
    {
        /** @var list<PendingEntry> $pending */
        $pending = $this->entityManager->createQueryBuilder()
            ->select('p', 'j', 'a')
            ->from(PendingEntry::class, 'p')
            ->join('p.journal', 'j')
            ->join('p.author', 'a')
            ->andWhere('p.dossier IN (:dossiers)')->setParameter('dossiers', $dossiers)
            ->getQuery()->getResult();
        $counts = [];
        foreach ($pending as $one) {
            if (!$one->getAuthor()->isStudent()) {
                continue;
            }
            $id = (int) $one->getDossier()->getId();
            $counts[$id] = ($counts[$id] ?? 0) + PendingBalance::unbalanced($one->getGroups(), null !== $one->getJournal()->getType()->counterpartNature());
        }

        return $counts;
    }

    /**
     * @param list<Dossier> $dossiers
     *
     * @return array<int, int> the pièces discarded, by dossier
     */
    private function discarded(array $dossiers): array
    {
        /** @var list<array{dossier: int|string, total: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(d.dossier) AS dossier', 'COUNT(d.id) AS total')
            ->from(Document::class, 'd')
            ->andWhere('d.dossier IN (:dossiers)')->setParameter('dossiers', $dossiers)
            ->andWhere('d.state = :discarded')->setParameter('discarded', DocumentState::Discarded)
            ->groupBy('d.dossier')
            ->getQuery()->getScalarResult();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['dossier']] = (int) $row['total'];
        }

        return $counts;
    }
}
