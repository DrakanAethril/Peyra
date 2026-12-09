<?php

declare(strict_types=1);

namespace App\Repository\Audit;

use App\Entity\Audit\AuditEvent;
use App\Enum\Audit\AuditAction;
use App\Enum\Audit\AuditActorRole;
use App\Service\Audit\DossierTrailCriteria;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AuditEvent> */
final class AuditEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditEvent::class);
    }

    /** @return list<AuditEvent> a page of a dossier's trail, newest first */
    public function findDossierPage(int $dossierId, DossierTrailCriteria $criteria, int $offset, int $limit): array
    {
        /* @var list<AuditEvent> */
        return $this->dossierQuery($dossierId, $criteria)
            ->orderBy('e.id', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return list<AuditEvent> the whole filter, for an export */
    public function findDossierAll(int $dossierId, DossierTrailCriteria $criteria): array
    {
        /* @var list<AuditEvent> */
        return $this->dossierQuery($dossierId, $criteria)->orderBy('e.id', 'DESC')->getQuery()->getResult();
    }

    public function countDossier(int $dossierId, DossierTrailCriteria $criteria): int
    {
        return (int) $this->dossierQuery($dossierId, $criteria)->select('COUNT(e.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * The gestures made in a dossier after a moment, but the restore points' own: what a return to
     * a point made then undoes (design-ux.md § 4.9, the récapitulatif).
     */
    public function countDossierSince(int $dossierId, \DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.dossierId = :dossier')
            ->andWhere('e.occurredAt > :since')
            ->andWhere('e.action NOT IN (:restore)')
            ->setParameter('dossier', $dossierId)
            ->setParameter('since', $since)
            ->setParameter('restore', [AuditAction::DossierOpened, AuditAction::RestorePointPosed, AuditAction::RestorePointFailed, AuditAction::RestorePointDeleted, AuditAction::DossierRestored, AuditAction::DossierRestorationFailed])
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * How many students left a line in these dossiers' trails, day by day of real time (`from` included, `to`
     * excluded): the trail of their gestures and openings, counted, never read.
     *
     * @param list<int> $dossierIds
     *
     * @return array<string, int> by day « 2026-12-09 »
     */
    public function countStudentsByDay(array $dossierIds, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if ([] === $dossierIds) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT DATE(occurred_at) AS day, COUNT(DISTINCT actor_id) AS students FROM audit_event'
            .' WHERE dossier_id IN (:dossiers) AND actor_role = :student AND occurred_at >= :from AND occurred_at < :to'
            .' GROUP BY DATE(occurred_at)',
            ['dossiers' => $dossierIds, 'student' => AuditActorRole::Student->value, 'from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')],
            ['dossiers' => ArrayParameterType::INTEGER],
        );
        $days = [];
        foreach ($rows as $row) {
            $day = $row['day'] ?? null;
            $students = $row['students'] ?? null;
            if (\is_string($day) && is_numeric($students)) {
                $days[$day] = (int) $students;
            }
        }

        return $days;
    }

    /** @return list<AuditAction> the gestures the dossier's trail holds, in the enum's order */
    public function actionsOfDossier(int $dossierId): array
    {
        $values = $this->createQueryBuilder('e')
            ->select('DISTINCT e.action AS action')
            ->andWhere('e.dossierId = :dossier')
            ->setParameter('dossier', $dossierId)
            ->getQuery()
            ->getSingleColumnResult();
        $held = [];
        foreach ($values as $value) {
            $action = $value instanceof AuditAction ? $value : (\is_string($value) ? AuditAction::tryFrom($value) : null);
            if (null !== $action && AuditAction::DossierOpened !== $action) {
                $held[] = $action;
            }
        }

        return array_values(array_filter(AuditAction::cases(), static fn (AuditAction $action): bool => \in_array($action, $held, true)));
    }

    private function dossierQuery(int $dossierId, DossierTrailCriteria $criteria): QueryBuilder
    {
        $query = $this->createQueryBuilder('e')
            ->andWhere('e.dossierId = :dossier')
            ->setParameter('dossier', $dossierId);
        if (null !== $criteria->role) {
            $query->andWhere('e.actorRole = :role')->setParameter('role', $criteria->role);
        }
        if (null !== $criteria->action) {
            $query->andWhere('e.action = :action')->setParameter('action', $criteria->action);
        } else {
            // An opening is not a gesture: the journal of accesses reads them (step 5.7), the trail does not.
            $query->andWhere('e.action <> :opened')->setParameter('opened', AuditAction::DossierOpened);
        }
        if ('' !== $criteria->text) {
            $query->andWhere('e.summary LIKE :text OR e.actorName LIKE :text')
                ->setParameter('text', '%'.addcslashes($criteria->text, '%_\\').'%');
        }

        return $query;
    }

    /** @return list<AuditEvent> the history of one subject, newest first */
    public function findForSubject(string $type, string $id, int $limit = 50): array
    {
        /* @var list<AuditEvent> */
        return $this->createQueryBuilder('e')
            ->addSelect('a')
            ->leftJoin('e.actor', 'a')
            ->andWhere('e.subjectType = :type')
            ->andWhere('e.subjectId = :id')
            ->setParameter('type', $type)
            ->setParameter('id', $id)
            ->orderBy('e.occurredAt', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
