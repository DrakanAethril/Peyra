<?php

declare(strict_types=1);

namespace App\Repository\EInvoicing;

use App\Entity\EInvoicing\EInvoice;
use App\Entity\EInvoicing\EInvoiceStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<EInvoiceStatus>
 */
final class EInvoiceStatusRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EInvoiceStatus::class);
    }

    /** @return list<EInvoiceStatus> the invoice's statuses in the order they were set */
    public function findOfInvoice(EInvoice $einvoice): array
    {
        /* @var list<EInvoiceStatus> */
        return $this->createQueryBuilder('s')
            ->where('s.einvoice = :einvoice')
            ->setParameter('einvoice', $einvoice)
            ->orderBy('s.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
