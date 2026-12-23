<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\EntryState;
use App\Enum\Accounting\JournalType;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Two doubts of the cadrage (step 12.2) that no receipt of the month says: money given back to a customer while the VAT
 * of the same amount received stays collected, and a service whose VAT is collected when billed among others that wait.
 * Each asks the books only when the month holds such an entry.
 */
final readonly class VatDoubts
{
    public function __construct(private EntityManagerInterface $entityManager, private VatLeftWaiting $receipts)
    {
    }

    /**
     * @param list<Entry> $entries the period's entries
     *
     * @return array<int, VatDoubt> by the entry's id
     */
    public function of(Dossier $dossier, array $entries, \DateTimeImmutable $until, bool $servicesOnDebits): array
    {
        $entries = array_values(array_filter($entries, static fn (Entry $entry): bool => $entry->isValidated() && null === $entry->getReversalOf()));

        return $this->moneyGivenBack($dossier, $entries, $until) + ($servicesOnDebits ? [] : $this->collectedWhenBilled($dossier, $entries, $until));
    }

    /**
     * A customer's account debited against the bank, for what a receipt of theirs that made VAT due had brought; none
     * when an entry of the month without customer takes VAT back.
     *
     * @param list<Entry> $entries
     *
     * @return array<int, VatDoubt>
     */
    private function moneyGivenBack(Dossier $dossier, array $entries, \DateTimeImmutable $until): array
    {
        $given = [];
        foreach ($entries as $entry) {
            $fact = VatBooks::fact($entry);
            if ($fact->touches('4457') || $fact->touches('4458')) {
                if ($fact->credited('4457') < 0 && $fact->credited('4458') > 0 && !$fact->touches('411')) {
                    return [];
                }
                continue;
            }
            if ($fact->credited('51') + $fact->credited('53') <= 0) {
                continue;
            }
            foreach ($entry->getLines() as $line) {
                if ($line->getDebit()->isPositive() && null !== $line->getThirdParty() && VatLeftWaiting::isCustomer($line->getAccount()->getNumber())) {
                    $given[] = ['entry' => $entry, 'party' => (int) $line->getThirdParty()->getId(), 'amount' => $line->getDebit()->cents];
                }
            }
        }
        if ([] === $given) {
            return [];
        }
        $taxed = $this->entityManager->createQueryBuilder()->select('IDENTITY(x.entry)')->from(EntryLine::class, 'x')->join('x.account', 'y')
            ->where("y.number LIKE '4457%'")->andWhere('x.credit > 0')->getDQL();
        $query = $this->entityManager->createQueryBuilder();
        /** @var list<array{entry: int|string, party: int|string, amount: Money, day: \DateTimeImmutable}> $rows */
        $rows = $query
            ->select('IDENTITY(l.entry) AS entry', 'IDENTITY(l.thirdParty) AS party', 'l.credit AS amount', 'e.entryDate AS day')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.dossier = :dossier')
            ->andWhere('e.state = :validated')
            ->andWhere('e.entryDate <= :until')
            ->andWhere('j.type <> :sales')
            ->andWhere('l.thirdParty IN (:parties)')
            ->andWhere('l.credit > 0')
            ->andWhere("a.number LIKE '411%' OR a.number LIKE '416%'")
            ->andWhere($query->expr()->in('e.id', $taxed))
            ->setParameter('dossier', $dossier)
            ->setParameter('validated', EntryState::Validated)
            ->setParameter('until', $until)
            ->setParameter('sales', JournalType::Sales)
            ->setParameter('parties', array_values(array_unique(array_column($given, 'party'))))
            ->getQuery()
            ->getArrayResult();
        if ([] === $rows) {
            return [];
        }
        $reversed = $this->receipts->reversed([...array_map(static fn (array $row): int => (int) $row['entry'], $rows), ...array_map(static fn (array $one): int => (int) $one['entry']->getId(), $given)]);
        $doubts = [];
        foreach ($given as $one) {
            $id = (int) $one['entry']->getId();
            if (!isset($reversed[$id]) && array_any($rows, static fn (array $row): bool => (int) $row['party'] === $one['party'] && $row['amount']->cents === $one['amount'] && $row['day'] <= $one['entry']->getEntryDate() && !isset($reversed[(int) $row['entry']]))) {
                $doubts[$id] = VatDoubt::RejectedReceipt;
            }
        }

        return $doubts;
    }

    /**
     * The invoices of services alone whose VAT is collected at once, when most of the company's wait on 445800: a
     * company that never waits (goods, or works taxed when billed) is told nothing.
     *
     * @param list<Entry> $entries
     *
     * @return array<int, VatDoubt>
     */
    private function collectedWhenBilled(Dossier $dossier, array $entries, \DateTimeImmutable $until): array
    {
        $found = [];
        foreach ($entries as $entry) {
            $fact = VatBooks::fact($entry);
            $accounts = array_map(static fn (VatLineFact $line): string => $line->account, $fact->lines);
            if (JournalType::Sales === $entry->getJournal()->getType() && $fact->credited('4457') > 0 && !$fact->touches('4458') && !$fact->touches('4191') && !$fact->touches('5')
                && ($fact->touches('704') || $fact->touches('705') || $fact->touches('706')) && !SaleNature::hasGoods($accounts)) {
                $found[(int) $entry->getId()] = VatDoubt::CollectedWhenBilled;
            }
        }
        if ([] === $found || $this->servicesBilled($dossier, '4458%', $until) <= $this->servicesBilled($dossier, '4457%', $until)) {
            return [];
        }

        return array_diff_key($found, $this->receipts->reversed(array_keys($found)));
    }

    /** The invoices of services whose VAT goes to these accounts. */
    private function servicesBilled(Dossier $dossier, string $accounts, \DateTimeImmutable $until): int
    {
        $services = $this->entityManager->createQueryBuilder()->select('IDENTITY(x.entry)')->from(EntryLine::class, 'x')->join('x.account', 'y')
            ->where("y.number LIKE '704%' OR y.number LIKE '705%' OR y.number LIKE '706%'")->andWhere('x.credit > 0')->getDQL();
        $query = $this->entityManager->createQueryBuilder();

        return (int) $query
            ->select('COUNT(DISTINCT e.id)')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.dossier = :dossier')
            ->andWhere('e.state = :validated')
            ->andWhere('e.entryDate <= :until')
            ->andWhere('j.type = :sales')
            ->andWhere('a.number LIKE :accounts')
            ->andWhere('l.credit > 0')
            ->andWhere($query->expr()->in('e.id', $services))
            ->setParameter('dossier', $dossier)
            ->setParameter('validated', EntryState::Validated)
            ->setParameter('until', $until)
            ->setParameter('sales', JournalType::Sales)
            ->setParameter('accounts', $accounts)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
