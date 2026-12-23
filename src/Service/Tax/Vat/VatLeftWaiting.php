<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Banking\Payment;
use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\EntryState;
use App\Enum\Accounting\JournalType;
use App\Service\Shared\Money;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The receipts of a period typed bank against customer while the VAT of the invoice they pay stays on
 * 445800 (step 11.2b): due, and in no line of the return. The invoice is the one the payment or the
 * lettering names; failing that, the only thing the customer can have paid - all their invoices wait on
 * 445800 - or the one waiting invoice of that very amount. An invoice brought by the à-nouveaux has no VAT to read:
 * nothing is said of its receipt; nor of any when the month's VAT was moved by an entry of its own, which names no
 * customer. No invoice of these customers waiting (a company on debits): one query, no more.
 */
final readonly class VatLeftWaiting
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<Entry> $entries the period's entries
     *
     * @return array<int, array{base: int, tax: int}> by the receipt's id, in cents
     */
    public function of(Dossier $dossier, array $entries, \DateTimeImmutable $until): array
    {
        $receipts = [];
        $parties = [];
        foreach ($entries as $entry) {
            if (self::movesAlone($entry)) {
                return [];
            }
            foreach (self::receiptLines($entry) as $line) {
                $receipts[(int) $entry->getId()][] = $line;
                $parties[(int) $line->getThirdParty()?->getId()] = true;
            }
        }
        if ([] === $receipts) {
            return [];
        }
        $waiting = $this->waitingInvoices($dossier, array_keys($parties), $until);
        if ([] === $waiting) {
            return [];
        }
        $reversed = $this->reversed([...array_keys($receipts), ...array_keys($waiting)]);
        $debits = $this->debits($dossier, array_keys($parties), $until);
        $payments = $this->payments(array_keys($receipts));
        $found = [];
        foreach ($receipts as $id => $lines) {
            if (isset($reversed[$id])) {
                continue;
            }
            $found[$id] = ['base' => 0, 'tax' => 0];
            // The invoices a payment names are the whole receipt's; otherwise each customer's line is read on its own.
            $parts = isset($payments[$id])
                ? [[array_sum(array_map(static fn (EntryLine $line): int => $line->getCredit()->cents, $lines)), $payments[$id]]]
                : array_map(static fn (EntryLine $line): array => [$line->getCredit()->cents, self::settledBy($line, $debits[(int) $line->getThirdParty()?->getId()] ?? [], $waiting, $reversed)], $lines);
            foreach ($parts as [$received, $settled]) {
                $left = self::leftBy($received, $settled, $waiting, $reversed);
                $found[$id]['base'] += $left['base'];
                $found[$id]['tax'] += $left['tax'];
            }
        }

        return array_filter($found, static fn (array $left): bool => 0 !== $left['tax']);
    }

    /**
     * What a sum received on these invoices makes due, of the VAT that waits.
     *
     * @param list<int>                                           $settled
     * @param array<int, array{base: int, tax: int, total: int}> $waiting
     * @param array<int, true>                                    $reversed
     *
     * @return array{base: int, tax: int}
     */
    private static function leftBy(int $received, array $settled, array $waiting, array $reversed): array
    {
        $base = $tax = $total = 0;
        foreach ($settled as $invoiceId) {
            $invoice = $waiting[$invoiceId] ?? null;
            if (null !== $invoice && !isset($reversed[$invoiceId])) {
                $base += $invoice['base'];
                $tax += $invoice['tax'];
                $total += $invoice['total'];
            }
        }
        if ($total <= 0) {
            return ['base' => 0, 'tax' => 0];
        }
        $paid = min($received, $total);

        return ['base' => self::share($base, $paid, $total), 'tax' => self::share($tax, $paid, $total)];
    }

    /**
     * The customers' lines of a validated receipt - money in, one customer or more credited (a remittance of
     * several cheques), no VAT moved -; none for any other entry.
     *
     * @return list<EntryLine>
     */
    private static function receiptLines(Entry $entry): array
    {
        if (!$entry->isValidated() || null !== $entry->getReversalOf()) {
            return [];
        }
        $money = false;
        $customers = [];
        foreach ($entry->getLines() as $line) {
            $account = $line->getAccount()->getNumber();
            if (str_starts_with($account, '4457') || str_starts_with($account, '4458')) {
                return [];
            }
            $money = $money || ($line->getDebit()->isPositive() && 1 === preg_match('/^5[134]/', $account));
            if ($line->getCredit()->isPositive() && null !== $line->getThirdParty() && self::isCustomer($account)) {
                $customers[] = $line;
            }
        }

        return $money ? $customers : [];
    }

    /**
     * The invoices a receipt typed by hand settles: those of its lettering, else the customer's when they
     * leave no doubt.
     *
     * @param list<array{entry: int, amount: int, account: string, letter: ?string}>     $debits   what the customer was billed
     * @param array<int, array{base: int, tax: int, total: int}>                          $waiting
     * @param array<int, true>                                                             $reversed
     *
     * @return list<int>
     */
    private static function settledBy(EntryLine $receipt, array $debits, array $waiting, array $reversed): array
    {
        $debits = array_values(array_filter($debits, static fn (array $debit): bool => !isset($reversed[$debit['entry']])));
        $letter = $receipt->getLetter();
        if (null !== $letter) {
            $account = $receipt->getAccount()->getNumber();

            return array_values(array_unique(array_map(
                static fn (array $debit): int => $debit['entry'],
                array_filter($debits, static fn (array $debit): bool => $debit['account'] === $account && $debit['letter'] === $letter),
            )));
        }
        $open = array_values(array_filter($debits, static fn (array $debit): bool => null === $debit['letter']));
        $received = $receipt->getCredit()->cents;
        $same = array_values(array_unique(array_map(static fn (array $debit): int => $debit['entry'], array_filter($open, static fn (array $debit): bool => $debit['amount'] === $received))));
        if ([] !== $same) {
            return [] === array_filter($same, static fn (int $id): bool => !isset($waiting[$id])) ? [$same[0]] : [];
        }

        return [] === array_filter($open, static fn (array $debit): bool => !isset($waiting[$debit['entry']])) ? array_values(array_unique(array_map(static fn (array $debit): int => $debit['entry'], $open))) : [];
    }

    /**
     * The invoices of these customers whose VAT waits on 445800, with their base, that VAT and their total.
     *
     * @param list<int> $parties
     *
     * @return array<int, array{base: int, tax: int, total: int}>
     */
    private function waitingInvoices(Dossier $dossier, array $parties, \DateTimeImmutable $until): array
    {
        $billed = $this->entityManager->createQueryBuilder()->select('IDENTITY(x.entry)')->from(EntryLine::class, 'x')->join('x.account', 'y')
            ->where('x.thirdParty IN (:parties)')->andWhere('x.debit > 0')->andWhere("y.number LIKE '411%' OR y.number LIKE '416%'")->getDQL();
        $query = $this->entityManager->createQueryBuilder();
        /** @var list<array{entry: int|string, account: string, debit: int|string, credit: int|string}> $rows */
        $rows = $query
            ->select('IDENTITY(l.entry) AS entry', 'a.number AS account', 'SUM(l.debit) AS debit', 'SUM(l.credit) AS credit')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.dossier = :dossier')
            ->andWhere('e.state = :validated')
            ->andWhere('e.entryDate <= :until')
            ->andWhere('j.type = :sales')
            ->andWhere($query->expr()->in('e.id', $billed))
            ->groupBy('l.entry')
            ->addGroupBy('a.number')
            ->setParameter('dossier', $dossier)
            ->setParameter('until', $until)
            ->setParameter('validated', EntryState::Validated)
            ->setParameter('sales', JournalType::Sales)
            ->setParameter('parties', $parties)
            ->getQuery()
            ->getArrayResult();
        $invoices = [];
        foreach ($rows as $row) {
            $id = (int) $row['entry'];
            $invoices[$id] ??= ['base' => 0, 'tax' => 0, 'total' => 0];
            $credited = (int) $row['credit'] - (int) $row['debit'];
            if (str_starts_with($row['account'], '4458')) {
                $invoices[$id]['tax'] += $credited;
            } elseif (str_starts_with($row['account'], '7')) {
                $invoices[$id]['base'] += $credited;
            } elseif (self::isCustomer($row['account'])) {
                $invoices[$id]['total'] -= $credited;
            }
        }

        return array_filter($invoices, static fn (array $invoice): bool => $invoice['tax'] > 0);
    }

    /**
     * What these customers were billed, line by line, the à-nouveaux included.
     *
     * @param list<int> $parties
     *
     * @return array<int, list<array{entry: int, amount: int, account: string, letter: ?string}>> by customer
     */
    private function debits(Dossier $dossier, array $parties, \DateTimeImmutable $until): array
    {
        /** @var list<array{party: int|string, entry: int|string, account: string, amount: Money, letter: ?string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(l.thirdParty) AS party', 'IDENTITY(l.entry) AS entry', 'a.number AS account', 'l.debit AS amount', 'l.letter AS letter')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.dossier = :dossier')
            ->andWhere('e.state = :validated')
            ->andWhere('e.entryDate <= :until')
            ->andWhere('j.type IN (:billing)')
            ->andWhere('l.thirdParty IN (:parties)')
            ->andWhere('l.debit > 0')
            ->andWhere("a.number LIKE '411%' OR a.number LIKE '416%'")
            ->orderBy('e.entryDate')
            ->addOrderBy('l.id')
            ->setParameter('dossier', $dossier)
            ->setParameter('validated', EntryState::Validated)
            ->setParameter('until', $until)
            ->setParameter('billing', [JournalType::Sales, JournalType::Opening])
            ->setParameter('parties', $parties)
            ->getQuery()
            ->getArrayResult();
        $debits = [];
        foreach ($rows as $row) {
            $debits[(int) $row['party']][] = ['entry' => (int) $row['entry'], 'amount' => $row['amount']->cents, 'account' => $row['account'], 'letter' => $row['letter']];
        }

        return $debits;
    }

    /**
     * The invoices the payments behind these receipts settle.
     *
     * @param list<int> $receipts
     *
     * @return array<int, list<int>> by receipt; one no payment is linked to is absent
     */
    private function payments(array $receipts): array
    {
        /** @var list<array{receipt: int|string, invoice: int|string|null}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(p.entry) AS receipt', 'IDENTITY(x.invoice) AS invoice')
            ->from(Payment::class, 'p')
            ->leftJoin('p.allocations', 'x')
            ->where('p.entry IN (:receipts)')
            ->setParameter('receipts', $receipts)
            ->getQuery()
            ->getArrayResult();
        $settled = [];
        foreach ($rows as $row) {
            if (null !== $row['invoice']) {
                $settled[(int) $row['receipt']][] = (int) $row['invoice'];
            }
        }

        return $settled;
    }

    /**
     * @param list<int> $entries
     *
     * @return array<int, true> those a reversal took back
     */
    private function reversed(array $entries): array
    {
        /** @var list<array{id: int|string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(e.reversalOf) AS id')
            ->from(Entry::class, 'e')
            ->where('e.reversalOf IN (:entries)')
            ->setParameter('entries', $entries)
            ->getQuery()
            ->getArrayResult();

        return array_fill_keys(array_map(static fn (array $row): int => (int) $row['id'], $rows), true);
    }

    /** VAT moved from 445800 to 445710 by an entry with no customer: the whole month's, perhaps. */
    private static function movesAlone(Entry $entry): bool
    {
        $collected = $waiting = false;
        foreach ($entry->getLines() as $line) {
            $number = $line->getAccount()->getNumber();
            if (self::isCustomer($number)) {
                return false;
            }
            $collected = $collected || str_starts_with($number, '4457');
            $waiting = $waiting || str_starts_with($number, '4458');
        }

        return $collected && $waiting && $entry->isValidated();
    }

    private static function isCustomer(string $account): bool
    {
        return str_starts_with($account, '411') || str_starts_with($account, '416');
    }

    private static function share(int $amount, int $paid, int $total): int
    {
        return BigRational::of($amount)->multipliedBy($paid)->dividedBy($total)->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
