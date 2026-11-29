<?php

declare(strict_types=1);

namespace App\Repository\SqlLab;

use App\Entity\SqlLab\SqlQuery;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: reads inside the current dossier's context (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<SqlQuery>
 */
final class SqlQueryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SqlQuery::class);
    }

    /** @return list<SqlQuery> the dossier's, by title */
    public function findAllByTitle(): array
    {
        /** @var list<SqlQuery> $queries */
        $queries = $this->createQueryBuilder('q')->orderBy('q.title')->addOrderBy('q.id')->getQuery()->getResult();

        return $queries;
    }

    /** The query joined to a mission's task, if any. */
    public function findJoined(string $taskKey): ?SqlQuery
    {
        /** @var ?SqlQuery $query */
        $query = $this->createQueryBuilder('q')->andWhere('q.taskKey = :key')->setParameter('key', $taskKey)
            ->orderBy('q.id', 'DESC')->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $query;
    }

    /** @return list<SqlQuery> those joined to a task */
    public function findAllJoined(): array
    {
        /** @var list<SqlQuery> $queries */
        $queries = $this->createQueryBuilder('q')->andWhere('q.taskKey IS NOT NULL')->orderBy('q.id')->getQuery()->getResult();

        return $queries;
    }
}
