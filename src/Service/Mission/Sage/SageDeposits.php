<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\MissionProgress;
use App\Entity\Mission\SageDeposit;
use App\Enum\Audit\AuditAction;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierKind;
use App\Enum\Mission\SageDepositState;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\SageDepositRepository;
use App\Repository\Mission\SageMissionCorrespondenceRepository;
use App\Service\Accounting\Fec\Deposit\FecDepositRefused;
use App\Service\Accounting\Fec\Deposit\FecDepositWriter;
use App\Service\Audit\AuditTrail;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Copy\DossierEraser;
use App\Service\Dossier\DossierHolders;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one door of the Sage deposits (lot 8, step 8.3; conception § 15): receive, make, reimport.
 *
 * - **`receive()`, in the request**: the file read (SageFecReading), the copy read
 *   (DossierPlanReader), the deposit planned with the mission's correspondences (SageDepositPlan);
 *   a refusal comes back whole, writing nothing - the depositor knows at once. Else the deposit is
 *   recorded, waiting, with its report, and queued for the background (SageDepositQueue).
 * - **`make()`, one pass of the background** (SageDepositRunner, under the deposit's lock and the
 *   copy's): the file read and planned again with the correspondences of the day, a new dossier of
 *   kind SageDeposit, the copy copied into it (DossierCopier, CopyKind::Template), what the plan
 *   creates and its entries written validated (FecDepositWriter); the copy's previous deposit on the
 *   mission replaced (its dossier deleted once the new one holds), the mission's progress handed in
 *   by the deposit, a line of audit trail. One transaction: a pass that fails leaves nothing.
 * - **`reimport()`**: the latest deposit of each copy of the mission sent back to be made again;
 *   **`retry()`**: one that failed, the same way.
 *
 * The deposit's dossier is dated as the copy is when it is made, and never moves; nothing here
 * reads the clock (the real times come from the caller).
 *
 * @phpstan-import-type DepositReport from SageDeposit
 * @phpstan-import-type CopyEntry from SageStartMatch
 */
final readonly class SageDeposits
{
    /** How many of the copy's entries « absentes de l'export » the report lists (the count is always whole). */
    public const int MAX_ABSENT = 100;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SageDepositRepository $deposits,
        private SageMissionCorrespondenceRepository $correspondences,
        private MissionProgressRepository $progresses,
        private DossierPlanReader $reader,
        private DossierCopier $copier,
        private DossierEraser $eraser,
        private DossierHolders $holders,
        private FecDepositWriter $writer,
        private SageDepositQueue $queue,
        private AuditTrail $auditTrail,
    ) {
    }

    /** The deposit recorded and queued, or the refusal of the file whole. */
    public function receive(MissionAssignment $assignment, Dossier $copy, string $bytes, string $fileName, User $by, \DateTimeImmutable $now): SageDeposit|SageFecRefusal
    {
        $mission = $assignment->getMission();
        if (!$mission->isOnSage()) {
            throw new \LogicException('A Sage export is deposited on a mission played on Sage.');
        }
        if (null === $this->entityManager->getRepository(DistributionCopy::class)->findOneBy(['distribution' => $assignment->getDistribution(), 'dossier' => $copy])) {
            throw new \LogicException('A deposit is made for a copy of the distribution the mission is given to.');
        }
        $plan = $this->plan($mission, $copy, $bytes, $fileName);
        if ($plan instanceof SageFecRefusal) {
            return $plan;
        }
        [$file, $deposit, $copyEntries, $rule] = $plan;

        $late = $now > $assignment->getDueAt();
        $record = new SageDeposit($assignment, $copy, $fileName, $bytes, $by, $now, $late, self::report($file, $deposit, $copyEntries, $rule));
        $this->entityManager->persist($record);
        $this->entityManager->flush();
        $this->auditTrail->record(AuditAction::SageDepositReceived, $by, 'mission', (string) $mission->getId(), \sprintf(
            'Mission « %s » : export Sage « %s » déposé pour %s%s',
            $mission->getTitle(),
            $record->getFileName(),
            $this->holderName($copy),
            $late ? ' (en retard)' : '',
        ), [
            'deposit' => $record->getId(),
            'copy' => $copy->getId(),
            'file' => $record->getFileName(),
            'sha256' => $record->getSha256(),
            'late' => $late,
        ]);
        $this->entityManager->flush();
        $this->queue->add($record);

        return $record;
    }

    /**
     * One pass of a deposit still waiting, in one transaction (a fault rolls it back and is thrown
     * to the caller, SageDepositRunner, which says it failed). A deposit a later one of the same copy
     * already follows is replaced without being made. The entity manager is cleared at the end:
     * entities loaded before are detached after.
     *
     * @return bool whether it was made
     */
    public function make(int $depositId, \DateTimeImmutable $now): bool
    {
        $deposit = $this->deposits->find($depositId);
        if (null === $deposit || !$deposit->isWaiting()) {
            return false;
        }
        $older = [];
        foreach ($this->deposits->findForCopy($deposit->getAssignment(), $deposit->getCopy()) as $other) {
            if ($other === $deposit || SageDepositState::Replaced === $other->getState()) {
                continue;
            }
            if ((int) $other->getId() > $depositId) {
                // A later deposit of the copy is the one that counts.
                $deposit->replace();
                $this->entityManager->flush();

                return false;
            }
            $older[] = $other;
        }
        $deposit->making();
        $this->entityManager->flush();

        $copy = $deposit->getCopy();
        $mission = $deposit->getAssignment()->getMission();
        $plan = $this->plan($mission, $copy, $deposit->bytes(), $deposit->getFileName());
        if ($plan instanceof SageFecRefusal) {
            throw new FecDepositRefused($plan->message);
        }
        [$file, $written, $copyEntries, $rule] = $plan;

        /** @var list<Dossier> $leaving the dossiers this deposit replaces */
        $leaving = array_values(array_filter([$deposit->getDossier(), ...array_map(static fn (SageDeposit $other): ?Dossier => $other->getDossier(), $older)]));
        $connection = $this->entityManager->getConnection();
        $made = null;
        $connection->beginTransaction();
        try {
            $made = new Dossier(DossierKind::SageDeposit, $copy->getCompany(), $copy->getDossierDate(), null, null, $now, $deposit->getDepositedBy());
            $this->entityManager->persist($made);
            $this->entityManager->flush();
            $this->copier->copy($copy, $made, CopyKind::Template);
            $count = $this->writer->write($made, $written->accounts, $written->journals, $written->thirdParties, $written->entries, $deposit->getDepositedBy());

            $deposit = $this->deposits->find($depositId) ?? throw new \LogicException('The deposit is being made.');
            $made = $this->entityManager->find(Dossier::class, $made->getId()) ?? throw new \LogicException('The deposit’s dossier was just written.');
            foreach ($older as $other) {
                $this->deposits->find((int) $other->getId())?->replace();
            }
            $deposit->ready($made, self::report($file, $written, $copyEntries, $rule), $now);
            $this->handIn($deposit);
            $this->auditTrail->inDossier($made, AuditAction::SageDepositMade, $deposit->getDepositedBy(), \sprintf(
                'Dépôt Sage de « %s » pour %s : %d écriture%s reprise%s, %d déjà dans le dossier de départ, %d écartée%s',
                $deposit->getFileName(),
                $this->holderName($deposit->getCopy()),
                $count,
                $count > 1 ? 's' : '',
                $count > 1 ? 's' : '',
                \count($written->present),
                \count($written->setAside),
                \count($written->setAside) > 1 ? 's' : '',
            ), [
                'deposit' => $depositId,
                'copy' => $deposit->getCopy()->getId(),
                'mission' => $mission->getId(),
                'file' => $deposit->getFileName(),
                'sha256' => $deposit->getSha256(),
                'written' => $count,
            ]);
            $this->entityManager->flush();
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();
            if (null !== $made?->getId()) {
                // The copy wrote its files before the rows were rolled back.
                $this->eraser->deleteFilesOf((int) $made->getId());
            }
            throw $failure;
        }

        // What the pass wrote is managed no more: the dossiers it replaces go row by row (DossierEraser),
        // and a flush after them must not meet their entries.
        $leavingIds = array_map(static fn (Dossier $dossier): ?int => $dossier->getId(), $leaving);
        $this->entityManager->clear();
        foreach ($leavingIds as $id) {
            $stale = null === $id ? null : $this->entityManager->find(Dossier::class, $id);
            if (null !== $stale) {
                $this->eraser->deleteDossier($stale);
            }
        }
        $this->entityManager->clear();

        return true;
    }

    /**
     * « Relancer » (review 8.11): a deposit that failed, still the latest of its copy, sent back to
     * be made again - the file and the time it was deposited stay its own. False when it is not.
     */
    public function retry(SageDeposit $deposit): bool
    {
        if (SageDepositState::Failed !== $deposit->getState() || $this->deposits->findLatestFor($deposit->getAssignment(), $deposit->getCopy()) !== $deposit) {
            return false;
        }
        $deposit->requeue();
        $this->entityManager->flush();
        $this->queue->add($deposit);

        return true;
    }

    /**
     * « Réimporter » (step 8.5): the latest deposit of each copy of the mission - made or failed -
     * read again with the correspondences of the day. Answers how many were sent back.
     */
    public function reimport(Mission $mission, User $by): int
    {
        $sent = 0;
        foreach ($this->deposits->findLatestOfMission((int) $mission->getId()) as $deposit) {
            if (\in_array($deposit->getState(), [SageDepositState::Ready, SageDepositState::Failed], true)) {
                $deposit->requeue();
                ++$sent;
            }
        }
        $this->auditTrail->record(AuditAction::SageDepositsReimported, $by, 'mission', (string) $mission->getId(), \sprintf('Mission « %s » : %d dépôt%s Sage réimporté%s', $mission->getTitle(), $sent, $sent > 1 ? 's' : '', $sent > 1 ? 's' : ''), ['count' => $sent]);
        $this->entityManager->flush();
        foreach ($this->deposits->findLatestOfMission((int) $mission->getId()) as $deposit) {
            if (SageDepositState::Pending === $deposit->getState()) {
                $this->queue->add($deposit);
            }
        }

        return $sent;
    }

    /**
     * The file read and the deposit planned on the copy as it stands, with the mission's decisions.
     *
     * @return array{SageFecFile, SageDepositPlan, array<int, CopyEntry>, list<SageCorrespondence>}|SageFecRefusal
     */
    public function plan(Mission $mission, Dossier $copy, string $bytes, string $fileName): array|SageFecRefusal
    {
        $file = SageFecReading::read($bytes, $fileName);
        if ($file instanceof SageFecRefusal) {
            return $file;
        }
        [$plan, $entries] = $this->reader->read($copy);
        $decisions = $this->correspondences->decisionsFor($mission);
        $deposit = SageDepositPlan::of($file, $plan, $decisions, $entries);
        if ($deposit instanceof SageFecRefusal) {
            return $deposit;
        }
        // What the rule alone proposes, for « Correspondances Sage »: the plan's own when nothing is imposed.
        $rule = [] === $decisions ? $deposit->correspondences : SageCorrespondenceRules::propose($file, $plan, []);

        return [$file, $deposit, $entries, $rule];
    }

    /** The mission handed in by the deposit (the last one counts): a Sage mission has no « Rendre la mission ». */
    private function handIn(SageDeposit $deposit): void
    {
        $progress = $this->progresses->findOneFor($deposit->getAssignment(), $deposit->getCopy());
        if (null === $progress) {
            $progress = new MissionProgress($deposit->getAssignment(), $deposit->getCopy());
            $this->entityManager->persist($progress);
        }
        $progress->markSubmitted($deposit->getDepositedBy(), null, $deposit->getDepositedAt());
    }

    /** « Lucas Bernard », or « Lucas Bernard, Inès Morel » for a group's copy. */
    private function holderName(Dossier $copy): string
    {
        $names = array_map(static fn (User $holder): string => $holder->getDisplayName(), $this->holders->of($copy));

        return [] === $names ? $copy->getName() : implode(', ', $names);
    }

    /**
     * @param array<int, CopyEntry>     $copyEntries
     * @param list<SageCorrespondence>  $rule        the correspondences the rule alone gives
     *
     * @return DepositReport
     */
    private static function report(SageFecFile $file, SageDepositPlan $plan, array $copyEntries, array $rule): array
    {
        $created = ['accounts' => [], 'thirdParties' => [], 'journals' => []];
        foreach ($plan->accounts as $account) {
            $created['accounts'][] = ['number' => $account->number, 'label' => $account->label];
        }
        foreach ($plan->thirdParties as $thirdParty) {
            $created['thirdParties'][] = ['code' => $thirdParty->code, 'name' => $thirdParty->name];
        }
        foreach ($plan->journals as $journal) {
            $created['journals'][] = ['code' => $journal->code, 'label' => $journal->label];
        }

        $ruled = [];
        foreach ($rule as $correspondence) {
            $ruled[$correspondence->kind->value.'#'.$correspondence->code] = $correspondence;
        }
        $codes = array_map(static fn (SageCorrespondence $applied): array => [
            'kind' => $applied->kind->value,
            'code' => $applied->code,
            'label' => $applied->label,
            'rule' => ($ruled[$applied->kind->value.'#'.$applied->code] ?? $applied)->match->value,
            'ruleTarget' => ($ruled[$applied->kind->value.'#'.$applied->code] ?? $applied)->target,
            'applied' => $applied->match->value,
            'appliedTarget' => $applied->target,
        ], $plan->correspondences);

        return [
            'written' => \count($plan->entries),
            'present' => \count($plan->present),
            'absent' => \count($plan->absent),
            'absentEntries' => array_map(static fn (int $id): array => ['journal' => $copyEntries[$id]['journal'], 'date' => $copyEntries[$id]['date'], 'piece' => $copyEntries[$id]['document']], \array_slice(array_values(array_filter($plan->absent, static fn (int $id): bool => isset($copyEntries[$id]))), 0, self::MAX_ABSENT)),
            'setAside' => array_map(static fn (SageSetAside $aside): array => [
                'line' => $aside->entry->line,
                'journal' => $aside->entry->journal,
                'date' => $aside->entry->date->format('Y-m-d'),
                'piece' => $aside->entry->piece,
                'label' => $aside->entry->label,
                'reason' => $aside->reason->value,
                'message' => $aside->message,
            ], $plan->setAside),
            'created' => $created,
            'codes' => $codes,
            'ignoredZones' => $file->ignoredZones,
            'regrouped' => $file->regrouped,
            'separator' => $file->separatorLabel(),
            'encoding' => $file->encoding,
        ];
    }
}
