<?php

declare(strict_types=1);

namespace App\Repository\EInvoicing;

use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\Sales\SalesDocument;
use App\Enum\EInvoicing\EInvoiceDirection;
use App\Enum\Sales\SalesDocumentType;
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

    /**
     * The invoices whose flow number or invoice number starts with what is typed (upper case, no space), newest first.
     *
     * @return list<EInvoice>
     */
    public function searchByNumber(Dossier $dossier, string $typed, int $limit): array
    {
        $like = addcslashes($typed, '%_\\').'%';

        /* @var list<EInvoice> */
        return $this->createQueryBuilder('e')
            ->where('e.dossier = :dossier')
            ->andWhere('e.flowNumber LIKE :like OR e.number LIKE :like')
            ->setParameter('dossier', $dossier)
            ->setParameter('like', $like)
            ->orderBy('e.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findIssued(Dossier $dossier, string $number): ?EInvoice
    {
        return $this->findOneBy(['dossier' => $dossier, 'direction' => EInvoiceDirection::Issued, 'number' => $number]);
    }

    /**
     * The invoices (not the credit notes nor the deposit invoices) the dossier deposited since that real time, in the
     * order they were deposited: what a mission's programmed customers' answers reach (step 6.3e).
     *
     * @return list<EInvoice>
     */
    public function findInvoicesDepositedSince(Dossier $dossier, \DateTimeImmutable $since): array
    {
        /* @var list<EInvoice> */
        return $this->createQueryBuilder('e')
            ->addSelect('d', 'c')
            ->join('e.salesDocument', 'd')
            ->join('d.customer', 'c')
            ->where('e.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('e.direction = :issued')->setParameter('issued', EInvoiceDirection::Issued)
            ->andWhere('d.type = :invoice')->setParameter('invoice', SalesDocumentType::Invoice)
            ->andWhere('e.depositedAt >= :since')->setParameter('since', $since)
            ->orderBy('e.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Every invoice the dossier issued on the platform, its document and customer with it, in the order deposited.
     *
     * @return list<EInvoice>
     */
    public function findIssuedOf(Dossier $dossier): array
    {
        /* @var list<EInvoice> */
        return $this->createQueryBuilder('e')
            ->addSelect('d', 'c')
            ->join('e.salesDocument', 'd')
            ->join('d.customer', 'c')
            ->where('e.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('e.direction = :issued')->setParameter('issued', EInvoiceDirection::Issued)
            ->orderBy('e.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Every invoice the platform made available to the dossier (step 6.3g), its pièce and supplier with it, in
     * the order received.
     *
     * @return list<EInvoice>
     */
    public function findReceivedOf(Dossier $dossier): array
    {
        /* @var list<EInvoice> */
        return $this->createQueryBuilder('e')
            ->addSelect('d', 't')
            ->join('e.document', 'd')
            ->leftJoin('d.thirdParty', 't')
            ->where('e.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('e.direction = :received')->setParameter('received', EInvoiceDirection::Received)
            ->orderBy('e.id', 'ASC')
            ->getQuery()->getResult();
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
