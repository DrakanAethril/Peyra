<?php

declare(strict_types=1);

namespace App\Repository\Payroll;

use App\Entity\Payroll\CollectiveAgreement;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The delivered collective agreements: global, read outside any dossier's context.
 *
 * @extends ServiceEntityRepository<CollectiveAgreement>
 */
final class CollectiveAgreementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CollectiveAgreement::class);
    }

    public function findOneByIdcc(string $idcc): ?CollectiveAgreement
    {
        return $this->findOneBy(['idcc' => $idcc]);
    }

    /** @return list<CollectiveAgreement> by IDCC */
    public function findAllByIdcc(): array
    {
        /* @var list<CollectiveAgreement> */
        return $this->findBy([], ['idcc' => 'ASC']);
    }
}
