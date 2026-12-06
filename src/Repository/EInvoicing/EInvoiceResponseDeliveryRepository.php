<?php

declare(strict_types=1);

namespace App\Repository\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoiceResponseDelivery;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * DossierOwned: read inside the dossier's context.
 *
 * @extends ServiceEntityRepository<EInvoiceResponseDelivery>
 */
final class EInvoiceResponseDeliveryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EInvoiceResponseDelivery::class);
    }

    /** @return array<int, list<string>> invoice id => the keys of the responses already handled */
    public function handledKeys(Dossier $dossier): array
    {
        /** @var list<array{invoice: int|string, responseKey: string}> $rows */
        $rows = $this->createQueryBuilder('d')
            ->select('IDENTITY(d.einvoice) AS invoice', 'd.responseKey')
            ->where('d.dossier = :dossier')
            ->setParameter('dossier', $dossier)
            ->getQuery()
            ->getArrayResult();
        $keys = [];
        foreach ($rows as $row) {
            $keys[(int) $row['invoice']][] = $row['responseKey'];
        }

        return $keys;
    }
}
