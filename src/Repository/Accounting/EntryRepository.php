<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\Journal;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\Period;
use App\Enum\Accounting\EntryState;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The dossier's entries, read inside its context (the `dossier` filter). Written by the Ledger
 * alone.
 *
 * @extends ServiceEntityRepository<Entry>
 */
final class EntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Entry::class);
    }

    /**
     * The brouillard, narrowed to a journal and/or a period, in date order then as drafted.
     *
     * @return list<Entry>
     */
    public function findDrafts(?Journal $journal = null, ?Period $period = null): array
    {
        $query = $this->withLines($this->createQueryBuilder('e'))
            ->andWhere('e.state = :draft')
            ->setParameter('draft', EntryState::Draft)
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->addOrderBy('l.position', 'ASC');
        if (null !== $journal) {
            $query->andWhere('e.journal = :journal')->setParameter('journal', $journal);
        }
        if (null !== $period) {
            $query->andWhere('e.period = :period')->setParameter('period', $period);
        }

        /* @var list<Entry> */
        return $query->getQuery()->getResult();
    }

    /** The highest number of the journal's sequence in the exercise, 0 before the first. */
    public function lastNumber(Journal $journal, Exercise $exercise): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('MAX(e.number)')
            ->andWhere('e.journal = :journal')
            ->andWhere('e.exercise = :exercise')
            ->setParameter('journal', $journal)
            ->setParameter('exercise', $exercise)
            ->getQuery()->getSingleScalarResult();
    }

    /** The reversal of a validated entry, or null while it stands. */
    public function findReversalOf(Entry $entry): ?Entry
    {
        return $this->findOneBy(['reversalOf' => $entry]);
    }

    /**
     * The reversals of these entries in one query (the grid's month, step 7.5), by the id of the
     * entry each reverses.
     *
     * @param list<Entry> $entries
     *
     * @return array<int, Entry>
     */
    public function findReversalsOf(array $entries): array
    {
        if ([] === $entries) {
            return [];
        }
        $reversals = [];
        /** @var list<Entry> $found */
        $found = $this->createQueryBuilder('e')
            ->andWhere('e.reversalOf IN (:entries)')
            ->setParameter('entries', $entries)
            ->getQuery()->getResult();
        foreach ($found as $reversal) {
            $reversed = $reversal->getReversalOf();
            if (null !== $reversed) {
                $reversals[(int) $reversed->getId()] = $reversal;
            }
        }

        return $reversals;
    }

    /** How many entries of the dossier are in the brouillard (the grid's counter). */
    public function countDrafts(): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.state = :draft')
            ->setParameter('draft', EntryState::Draft)
            ->getQuery()->getSingleScalarResult();
    }

    /** How many entries the journal carries; `validated` counts the validated ones only. */
    public function countInJournal(Journal $journal, bool $validated = false): int
    {
        $query = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.journal = :journal')
            ->setParameter('journal', $journal);
        if ($validated) {
            $query->andWhere('e.state = :validated')->setParameter('validated', EntryState::Validated);
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    /**
     * The entries of a journal in a month, as the entry grid lists them: by date, then in the order they
     * were written. Lines are loaded with them.
     *
     * @return list<Entry>
     */
    public function findInJournalPeriod(Journal $journal, Period $period): array
    {
        /* @var list<Entry> */
        return $this->withLines($this->createQueryBuilder('e'))
            ->andWhere('e.journal = :journal')
            ->andWhere('e.period = :period')
            ->setParameter('journal', $journal)
            ->setParameter('period', $period)
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->addOrderBy('l.position', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The entries of the journal in the exercise that carry this document reference, but the one
     * given: what makes a document a possible duplicate (EntryControls).
     *
     * @return list<Entry>
     */
    public function findByDocument(Journal $journal, Exercise $exercise, string $document, ?int $except = null): array
    {
        $query = $this->createQueryBuilder('e')
            ->andWhere('e.journal = :journal')
            ->andWhere('e.exercise = :exercise')
            ->andWhere('e.document = :document')
            ->setParameter('journal', $journal)
            ->setParameter('exercise', $exercise)
            ->setParameter('document', $document)
            ->orderBy('e.id', 'ASC');
        if (null !== $except) {
            $query->andWhere('e.id <> :except')->setParameter('except', $except);
        }

        /* @var list<Entry> */
        return $query->getQuery()->getResult();
    }

    /**
     * The dossier's entries carrying this pièce reference, in any journal and exercise, by date
     * (MariaDB's collation ignores the case): what a pièce's sheet lists as its entries.
     *
     * @return list<Entry>
     */
    public function findByDocumentReference(Dossier $dossier, string $document): array
    {
        /* @var list<Entry> */
        return $this->createQueryBuilder('e')
            ->addSelect('j')
            ->join('e.journal', 'j')
            ->andWhere('e.dossier = :dossier')
            ->andWhere('e.document = :document')
            ->setParameter('dossier', $dossier)
            ->setParameter('document', $document)
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The entries of a journal in an exercise, by date then as written, their lines, accounts and
     * third parties loaded (the à-nouveaux of an exercise).
     *
     * @return list<Entry>
     */
    public function findInJournalExercise(Journal $journal, Exercise $exercise): array
    {
        /* @var list<Entry> */
        return $this->createQueryBuilder('e')
            ->addSelect('l', 'a', 't')
            ->leftJoin('e.lines', 'l')
            ->leftJoin('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->andWhere('e.journal = :journal')
            ->andWhere('e.exercise = :exercise')
            ->setParameter('journal', $journal)
            ->setParameter('exercise', $exercise)
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->addOrderBy('l.position', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The validated entries of an exercise with their journal, lines, accounts and third parties
     * (the FEC, step 1.9a), in no particular order.
     *
     * @return list<Entry>
     */
    public function findValidatedInExercise(Exercise $exercise): array
    {
        /* @var list<Entry> */
        return $this->createQueryBuilder('e')
            ->addSelect('j', 'l', 'a', 't')
            ->join('e.journal', 'j')
            ->leftJoin('e.lines', 'l')
            ->leftJoin('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->andWhere('e.exercise = :exercise')
            ->andWhere('e.state = :validated')
            ->setParameter('exercise', $exercise)
            ->setParameter('validated', EntryState::Validated)
            ->addOrderBy('l.position', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The entries of an exercise with their lines, accounts and third parties - the validated ones, and
     * the brouillard too when asked -, by date then id: what its closing reads (step 3.8).
     *
     * @return list<Entry>
     */
    public function findForClosing(Exercise $exercise, bool $withDrafts): array
    {
        $query = $this->createQueryBuilder('e')
            ->addSelect('l', 'a', 't')
            ->leftJoin('e.lines', 'l')
            ->leftJoin('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->andWhere('e.exercise = :exercise')
            ->setParameter('exercise', $exercise)
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->addOrderBy('l.position', 'ASC');
        if (!$withDrafts) {
            $query->andWhere('e.state = :validated')->setParameter('validated', EntryState::Validated);
        }

        /* @var list<Entry> */
        return $query->getQuery()->getResult();
    }

    /**
     * The brouillard of an exercise, in date order then as drafted (its closing validates it).
     *
     * @return list<Entry>
     */
    public function findDraftsInExercise(Exercise $exercise): array
    {
        /* @var list<Entry> */
        return $this->createQueryBuilder('e')
            ->andWhere('e.exercise = :exercise')
            ->andWhere('e.state = :draft')
            ->setParameter('exercise', $exercise)
            ->setParameter('draft', EntryState::Draft)
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return array{all: int, validated: int} how many entries the exercise holds */
    public function countInExercise(Exercise $exercise): array
    {
        $all = (int) $this->createQueryBuilder('e')->select('COUNT(e.id)')->andWhere('e.exercise = :exercise')
            ->setParameter('exercise', $exercise)->getQuery()->getSingleScalarResult();

        return ['all' => $all, 'validated' => $all - $this->countDraftsInExercise($exercise)];
    }

    /** How many entries of the exercise are still in the brouillard. */
    public function countDraftsInExercise(Exercise $exercise): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->andWhere('e.exercise = :exercise')
            ->andWhere('e.state = :draft')
            ->setParameter('exercise', $exercise)
            ->setParameter('draft', EntryState::Draft)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * An entry read with all that the grid and the brouillard draw of it: its lines, their account
     * and third party, their ventilation (section and axis) - one query where a line at a time
     * made one each (step 7.5).
     */
    /**
     * Loads, in one query, the lines of these entries with their accounts, third parties and
     * ventilations - what the Ledger reads to check them again before validating. An entry already
     * managed gets its collections filled; nothing is reloaded that was already there.
     *
     * @param list<Entry> $entries
     */
    public function loadLines(array $entries): void
    {
        if ([] === $entries) {
            return;
        }
        $this->withLines($this->createQueryBuilder('e'))
            ->andWhere('e IN (:entries)')
            ->setParameter('entries', $entries)
            ->getQuery()
            ->getResult();
    }

    /**
     * The state of these entries in the database, their rows locked for the rest of the transaction
     * (SELECT … FOR UPDATE): one query for a whole validation rather than a refresh per entry.
     *
     * @param list<Entry> $entries
     *
     * @return array<int, EntryState> by entry id
     */
    public function lockedStates(array $entries): array
    {
        if ([] === $entries) {
            return [];
        }
        /** @var list<array{id: int|string, state: EntryState}> $rows */
        $rows = $this->createQueryBuilder('e')
            ->select('e.id', 'e.state')
            ->andWhere('e IN (:entries)')
            ->setParameter('entries', $entries)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();
        $states = [];
        foreach ($rows as $row) {
            $states[(int) $row['id']] = $row['state'];
        }

        return $states;
    }

    private function withLines(QueryBuilder $query): QueryBuilder
    {
        return $query
            ->addSelect('l', 'a', 't', 'al', 'als', 'alx')
            ->leftJoin('e.lines', 'l')
            ->leftJoin('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->leftJoin('l.allocations', 'al')
            ->leftJoin('al.section', 'als')
            ->leftJoin('als.axis', 'alx');
    }
}
