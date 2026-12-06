<?php

declare(strict_types=1);

namespace App\Repository\Sales;

use App\Entity\Dossier\Dossier;
use App\Entity\Sales\SalesDocument;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Sales\SalesDocumentState;
use App\Enum\Sales\SalesDocumentType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The commercial documents are DossierOwned: every method reads inside the dossier's context.
 *
 * @extends ServiceEntityRepository<SalesDocument>
 */
final class SalesDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SalesDocument::class);
    }

    /** The document's state as the database holds it now, whatever this request's copy says (review 2.12a). */
    public function currentState(SalesDocument $document): ?SalesDocumentState
    {
        $state = $this->createQueryBuilder('d')
            ->select('d.state')
            ->andWhere('d.id = :id')
            ->setParameter('id', $document->getId())
            ->getQuery()
            ->getSingleColumnResult()[0] ?? null;

        return $state instanceof SalesDocumentState ? $state : (\is_string($state) ? SalesDocumentState::tryFrom($state) : null);
    }

    /**
     * A list's documents: drafts first (newest first), then the validated ones by number, newest first.
     *
     * @param list<SalesDocumentType> $types
     *
     * @return list<SalesDocument>
     */
    public function findOfTypes(Dossier $dossier, array $types): array
    {
        /** @var list<SalesDocument> $documents */
        $documents = $this->createQueryBuilder('d')
            ->addSelect('c')
            ->join('d.customer', 'c')
            ->andWhere('d.dossier = :dossier')
            ->andWhere('d.type IN (:types)')
            ->setParameter('dossier', $dossier)
            ->setParameter('types', $types)
            ->orderBy('d.state', 'ASC')
            ->addOrderBy('d.date', 'DESC')
            ->addOrderBy('d.number', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $documents;
    }

    /** @return list<SalesDocument> the documents made from this one, oldest first */
    public function findMadeFrom(SalesDocument $source): array
    {
        return $this->findBy(['source' => $source], ['id' => 'ASC']);
    }

    /** @return list<SalesDocument> the validated credit notes of an invoice */
    public function findValidatedCreditNotesOf(SalesDocument $invoice): array
    {
        return $this->findBy(['source' => $invoice, 'type' => SalesDocumentType::CreditNote, 'state' => SalesDocumentState::Validated], ['id' => 'ASC']);
    }

    /** The internal cancellation credit note made from an invoice, draft or validated (step 6.3e); null for none. */
    public function findCancellationOf(SalesDocument $invoice): ?SalesDocument
    {
        return $this->findOneBy(['source' => $invoice, 'type' => SalesDocumentType::CreditNote, 'internalCancellation' => true], ['id' => 'DESC']);
    }

    /** @return list<int> the ids of the invoices a validated internal cancellation credit note cancels, in the dossier (step 6.3e) */
    public function findCancelledInvoiceIds(Dossier $dossier): array
    {
        /** @var list<array{source: int|string}> $rows */
        $rows = $this->createQueryBuilder('d')
            ->select('IDENTITY(d.source) AS source')
            ->where('d.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('d.internalCancellation = true')
            ->andWhere('d.state = :validated')->setParameter('validated', SalesDocumentState::Validated)
            ->getQuery()->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['source'], $rows);
    }

    public function countForCustomer(ThirdParty $customer): int
    {
        return $this->count(['customer' => $customer]);
    }
}
