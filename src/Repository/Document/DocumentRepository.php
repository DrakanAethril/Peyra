<?php

declare(strict_types=1);

namespace App\Repository\Document;

use App\Entity\Accounting\Entry;
use App\Entity\Document\Document;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoice;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Document\DocumentState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Pièces are DossierOwned: every method reads inside the current dossier's context
 * (DossierContext), and throws outside one.
 *
 * @extends ServiceEntityRepository<Document>
 */
final class DocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Document::class);
    }

    /** The pièce's state as the database holds it now, whatever this request's copy says (review 2.12a). */
    public function currentState(Document $document): ?DocumentState
    {
        $state = $this->createQueryBuilder('d')
            ->select('d.state')
            ->andWhere('d.id = :id')
            ->setParameter('id', $document->getId())
            ->getQuery()
            ->getSingleColumnResult()[0] ?? null;

        return $state instanceof DocumentState ? $state : (\is_string($state) ? DocumentState::tryFrom($state) : null);
    }

    /** @return list<Document> the dossier's pièces, the latest arrived first, their third parties loaded */
    public function findByDossier(Dossier $dossier): array
    {
        /* @var list<Document> */
        return $this->createQueryBuilder('d')
            ->addSelect('t')
            ->leftJoin('d.thirdParty', 't')
            ->andWhere('d.dossier = :dossier')
            ->setParameter('dossier', $dossier)
            ->andWhere($this->arrived($dossier, 'd'))
            ->orderBy('d.receivedOn', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findOneInDossier(Dossier $dossier, int $id): ?Document
    {
        /* @var Document|null */
        return $this->createQueryBuilder('d')
            ->andWhere('d.dossier = :dossier')
            ->andWhere('d.id = :id')
            ->andWhere($this->arrived($dossier, 'd'))
            ->setParameter('dossier', $dossier)
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<Document> the second arrivals of a pièce (its « doublon », step 2.2b) */
    public function findDuplicatesOf(Document $first): array
    {
        /* @var list<Document> */
        return $this->createQueryBuilder('d')
            ->andWhere('d.dossier = :dossier')
            ->andWhere('d.duplicateOf = :first')
            ->setParameter('dossier', $first->getDossier())
            ->setParameter('first', $first)
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** The rail's counter: the pièces still to process (« à traiter » and « en cours »). */
    public function countToProcess(Dossier $dossier): int
    {
        $count = $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.dossier = :dossier')
            ->andWhere('d.state IN (:states)')
            ->andWhere($this->arrived($dossier, 'd'))
            ->setParameter('dossier', $dossier)
            ->setParameter('states', [DocumentState::ToProcess, DocumentState::InProgress])
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    /** The pièces that have arrived in the dossier (a mission's task « pièces traitées », step 2.9b). */
    public function countArrived(Dossier $dossier): int
    {
        $count = $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.dossier = :dossier')
            ->andWhere($this->arrived($dossier, 'd'))
            ->setParameter('dossier', $dossier)
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($count) ? (int) $count : 0;
    }

    /** The pièce F10 opens after this one (design-ux.md § 4.3): the next one still to process in the inbox's order, else the first. */
    public function findNextOpen(Dossier $dossier, Document $after): ?Document
    {
        $open = array_values(array_filter($this->findByDossier($dossier), static fn (Document $one): bool => $one !== $after && $one->getState()->isOpen()));
        $all = $this->findByDossier($dossier);
        $position = array_search($after, $all, true);
        foreach ($open as $candidate) {
            if (false !== $position && array_search($candidate, $all, true) > $position) {
                return $candidate;
            }
        }

        return $open[0] ?? null;
    }

    /**
     * A pièce exists in a student's or a group's dossier once the dossier's date has reached the day
     * it arrives on (a mission's « Pièces », step 2.9a); a template shows them all, to the teacher
     * preparing it.
     */
    /**
     * A template's pièces that can be sent to a class during a mission (step 2.10): open, and not
     * the second arrival of another (a doublon names its first in its own dossier only).
     *
     * @return list<Document>
     */
    public function findSendable(Dossier $template): array
    {
        /* @var list<Document> */
        return $this->createQueryBuilder('d')
            ->addSelect('t')
            ->leftJoin('d.thirdParty', 't')
            ->andWhere('d.dossier = :dossier')->setParameter('dossier', $template)
            ->andWhere('d.state IN (:open)')->setParameter('open', [DocumentState::ToProcess, DocumentState::InProgress])
            ->andWhere('d.duplicateOf IS NULL')
            ->orderBy('d.receivedOn', 'ASC')->addOrderBy('d.id', 'ASC')
            ->getQuery()->getResult();
    }

    /** The pièce posted to that entry, if any: the one a construction's print pass made for it (step 10.7). */
    public function findOneByEntry(Entry $entry): ?Document
    {
        return $this->findOneBy(['entry' => $entry], ['id' => 'ASC']);
    }

    /** @return list<Document> every pièce of the dossier, arrived or not (in its context) */
    public function findAllInDossier(Dossier $dossier): array
    {
        return $this->findBy(['dossier' => $dossier]);
    }

    /** A Factur-X of this supplier, number and year is already among the dossier's pièces (step 6.3f): the platform's rule DOUBLON. */
    public function holdsEInvoice(Dossier $dossier, ThirdParty $supplier, string $number, int $year): bool
    {
        return null !== $this->createQueryBuilder('d')
            ->select('d.id')
            ->andWhere('d.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('d.einvoiceXml IS NOT NULL')
            ->andWhere('d.thirdParty = :supplier')->setParameter('supplier', $supplier)
            ->andWhere('d.number = :number')->setParameter('number', $number)
            ->andWhere('d.documentDate BETWEEN :from AND :to')
            ->setParameter('from', new \DateTimeImmutable(\sprintf('%d-01-01', $year)))
            ->setParameter('to', new \DateTimeImmutable(\sprintf('%d-12-31', $year)))
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /**
     * The Factur-X pièces of a student's dossier arrived by its date that the platform has not yet made
     * available (step 6.3f, EInvoicePlatform::receiveDue()), in the order they arrived.
     *
     * @return list<Document>
     */
    public function findEInvoicesToReceive(Dossier $dossier): array
    {
        /* @var list<Document> */
        return $this->createQueryBuilder('d')
            ->leftJoin(EInvoice::class, 'e', 'WITH', 'e.document = d')
            ->andWhere('d.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere('d.einvoiceXml IS NOT NULL')
            ->andWhere('d.generation IS NOT NULL') // a Factur-X deposited by hand never went through the platform (step 6.3g)
            ->andWhere('e.id IS NULL')
            ->andWhere('d.receivedOn <= :on')->setParameter('on', $dossier->getDossierDate()->format('Y-m-d'))
            ->orderBy('d.receivedOn', 'ASC')->addOrderBy('d.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The dossier's other pièces of the same supplier and the same number, not set aside: the same invoice
     * received twice (a Factur-X's control, step 6.3g). None for a pièce without supplier or number.
     *
     * @return list<Document>
     */
    public function findSameInvoice(Document $document): array
    {
        $thirdParty = $document->getThirdParty();
        $number = $document->getNumber();
        if (null === $thirdParty || null === $number || '' === $number) {
            return [];
        }
        $dossier = $document->getDossier();

        /* @var list<Document> */
        return $this->createQueryBuilder('d')
            ->andWhere('d.dossier = :dossier')->setParameter('dossier', $dossier)
            ->andWhere($this->arrived($dossier, 'd'))
            ->andWhere('d.thirdParty = :thirdParty')->setParameter('thirdParty', $thirdParty)
            ->andWhere('d.number = :number')->setParameter('number', $number)
            ->andWhere('d.id <> :id')->setParameter('id', (int) $document->getId())
            ->andWhere('d.state <> :discarded')->setParameter('discarded', DocumentState::Discarded)
            ->orderBy('d.id', 'ASC')
            ->getQuery()->getResult();
    }

    private function arrived(Dossier $dossier, string $alias): string
    {
        return $dossier->isTemplate() ? '1 = 1' : \sprintf("%s.receivedOn <= '%s'", $alias, $dossier->getDossierDate()->format('Y-m-d'));
    }
}
