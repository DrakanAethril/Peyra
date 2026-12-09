<?php

declare(strict_types=1);

namespace App\Repository\Connector;

use App\Entity\Connector\OAuthClient;
use App\Entity\Connector\OAuthGrant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OAuthClient> */
final class OAuthClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthClient::class);
    }

    public function findOneByClientId(string $clientId): ?OAuthClient
    {
        return $this->findOneBy(['clientId' => $clientId]);
    }

    /**
     * Retention: clients registered before $before that no teacher ever consented to. Registration is
     * open to the internet, so these are what an automated registration leaves behind.
     *
     * @return int how many were deleted
     */
    public function deleteUnconsentedBefore(\DateTimeImmutable $before): int
    {
        $consented = $this->getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(g.client)')
            ->from(OAuthGrant::class, 'g');

        return $this->createQueryBuilder('c')
            ->delete()
            ->where('c.createdAt < :before')
            ->andWhere('c.id NOT IN ('.$consented->getDQL().')')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }
}
