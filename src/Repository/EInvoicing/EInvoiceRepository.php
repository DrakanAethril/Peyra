<?php

declare(strict_types=1);

namespace App\Repository\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\EInvoiceDirection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<EInvoice>
 */
final class EInvoiceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EInvoice::class);
    }

    public function findOfSalesDocument(SalesDocument $document): ?EInvoice
    {
        return $this->findOneBy(['salesDocument' => $document]);
    }

    public function findIssued(Dossier $dossier, string $number): ?EInvoice
    {
        return $this->findOneBy(['dossier' => $dossier, 'direction' => EInvoiceDirection::Issued, 'number' => $number]);
    }

    /** The rule DOUBLON: an invoice of this seller, number and year is already on the platform. */
    public function holds(Dossier $dossier, string $sellerSiren, string $number, int $year): bool
    {
        return null !== $this->findOneBy(['dossier' => $dossier, 'sellerSiren' => $sellerSiren, 'number' => $number, 'issueYear' => $year]);
    }

    /** How many flows the dossier deposited in a year: the next flow's number follows. */
    public function countFlows(Dossier $dossier, int $year): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.dossier = :dossier')
            ->andWhere('e.flowNumber LIKE :prefix')
            ->setParameter('dossier', $dossier)
            ->setParameter('prefix', \sprintf('FX-%d-%%', $year))
            ->getQuery()
            ->getSingleScalarResult();
    }
}
