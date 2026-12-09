<?php

declare(strict_types=1);

namespace App\Repository\Connector;

use App\Entity\Connector\OAuthGrant;
use App\Entity\Connector\OAuthToken;
use App\Entity\Identity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OAuthGrant> */
final class OAuthGrantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthGrant::class);
    }

    /**
     * The connections still alive: not revoked, and holding a refresh token that has not run out - a
     * grant whose last refresh token expired opens nothing any more, and listing it would offer to
     * revoke what is already closed.
     *
     * @return list<OAuthGrant> most recently used first
     */
    public function findLive(\DateTimeImmutable $now, ?User $user = null): array
    {
        $alive = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(OAuthToken::class, 't')
            ->where('t.grant = g')
            ->andWhere('t.expiresAt > :now')
            ->andWhere('t.rotatedAt IS NULL');

        $query = $this->createQueryBuilder('g')
            ->addSelect('c', 'u')
            ->join('g.client', 'c')
            ->join('g.user', 'u')
            ->where('g.revokedAt IS NULL')
            ->andWhere('EXISTS ('.$alive->getDQL().')')
            ->setParameter('now', $now)
            ->orderBy('g.lastUsedAt', 'DESC')
            ->addOrderBy('g.createdAt', 'DESC')
            ->addOrderBy('g.id', 'DESC');
        if (null !== $user) {
            $query->andWhere('g.user = :user')->setParameter('user', $user);
        }

        /* @var list<OAuthGrant> */
        return $query->getQuery()->getResult();
    }

    /** @return list<OAuthGrant> every grant of the teacher not yet revoked, live or not */
    public function findUnrevokedFor(User $user): array
    {
        /* @var list<OAuthGrant> */
        return $this->createQueryBuilder('g')
            ->where('g.user = :user')
            ->andWhere('g.revokedAt IS NULL')
            ->setParameter('user', $user)
            ->getQuery()
            ->getResult();
    }
}
