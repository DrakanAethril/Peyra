<?php

declare(strict_types=1);

namespace App\Repository\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EReportingFiling;
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\EReportingStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<EReportingFiling>
 */
final class EReportingFilingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EReportingFiling::class);
    }

    /**
     * Every transmission of a kind, oldest first.
     *
     * @return list<EReportingFiling>
     */
    public function findOfDossier(Dossier $dossier, EReportingKind $kind): array
    {
        /* @var list<EReportingFiling> */
        return $this->createQueryBuilder('f')
            ->where('f.dossier = :dossier')
            ->andWhere('f.kind = :kind')
            ->setParameter('dossier', $dossier)
            ->setParameter('kind', $kind)
            ->orderBy('f.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every transmission of several dossiers and kinds, oldest first, by dossier.
     *
     * @param list<Dossier>       $dossiers
     * @param list<EReportingKind> $kinds
     *
     * @return array<int, list<EReportingFiling>>
     */
    public function findOfDossiers(array $dossiers, array $kinds): array
    {
        /** @var list<EReportingFiling> $filings */
        $filings = $this->createQueryBuilder('f')
            ->where('f.dossier IN (:dossiers)')
            ->andWhere('f.kind IN (:kinds)')
            ->setParameter('dossiers', $dossiers)
            ->setParameter('kinds', $kinds)
            ->orderBy('f.id', 'ASC')
            ->getQuery()
            ->getResult();
        $byDossier = [];
        foreach ($filings as $filing) {
            $byDossier[(int) $filing->getDossier()->getId()][] = $filing;
        }

        return $byDossier;
    }

    /** The period's transmission accepted (300), if any. */
    public function findDeposited(Dossier $dossier, EReportingKind $kind, \DateTimeImmutable $periodStart): ?EReportingFiling
    {
        /* @var ?EReportingFiling */
        return $this->createQueryBuilder('f')
            ->where('f.dossier = :dossier')
            ->andWhere('f.kind = :kind')
            ->andWhere('f.periodStart = :start')
            ->andWhere('f.status = :deposited')
            ->setParameter('dossier', $dossier)
            ->setParameter('kind', $kind)
            ->setParameter('start', $periodStart->format('Y-m-d'))
            ->setParameter('deposited', EReportingStatus::Deposited)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneByNumber(Dossier $dossier, string $number): ?EReportingFiling
    {
        return $this->findOneBy(['dossier' => $dossier, 'number' => $number]);
    }

    /** How many transmissions the dossier made in a year of its dates: the next number follows. */
    public function countInYear(Dossier $dossier, int $year): int
    {
        return (int) $this->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->where('f.dossier = :dossier')
            ->andWhere('f.number LIKE :prefix')
            ->setParameter('dossier', $dossier)
            ->setParameter('prefix', \sprintf('ER-%d-%%', $year))
            ->getQuery()
            ->getSingleScalarResult();
    }
}
