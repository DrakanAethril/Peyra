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
 * 445800 (step 11.2b), or moved for another amount (step 12.2): due, and in no line of the return. The invoice is the one
 * the payment or the lettering names; failing that, the only thing the customer can have paid - all their invoices wait on
 * 445800 - or the one waiting invoice of that very amount. A company whose next exercise is open keeps the invoice itself:
 * its line of the à-nouveaux is read as the invoice.
 *
 * What does not settle that way is a VatDoubt, never a gap: an invoice only the à-nouveaux hold (they carry no VAT by
 * customer), a customer not lettered who owes several, a part paid with another VAT than that part's, the month's VAT
 * moved by an entry of its own, which names no customer, for less than the receipts left. Nothing waiting, in the month
 * nor in the à-nouveaux (a company on debits): two queries, no more.
 *
 * @phpstan-type Waiting array{base: int, tax: int, total: int}
 * @phpstan-type Billed array{entry: int, amount: int, account: string, letter: ?string, opening: bool}
 */
final readonly class VatLeftWaiting
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * @param list<Entry> $entries the period's entries
     *
     * @return array{left: array<int, array{base: int, tax: int}>, doubts: array<int, VatDoubt>} by the receipt's id, in cents
     */
    public function of(Dossier $dossier, array $entries, \DateTimeImmutable $until): array
    {
        $apart = [];
        $receipts = [];
        $parties = [];
        foreach ($entries as $entry) {
            $moved = self::movedAlone($entry);
            if (null !== $moved) {
                $apart[(int) $entry->getId()] = $moved;
            }
            foreach (self::receiptLines($entry) as $line) {
                $receipts[(int) $entry->getId()][] = $line;
                $parties[(int) $line->getThirdParty()?->getId()] = true;
            }
        }
        if ([] === $receipts) {
            return ['left' => [], 'doubts' => []];
        }
        $waiting = $this->waitingInvoices($dossier, array_keys($parties), $until);
        $opening = $this->openingWaits($dossier, $until);
        if ([] === $waiting && !$opening) {
            return ['left' => [], 'doubts' => []];
        }
        $moves = [];
        foreach ($entries as $entry) {
            $moves[(int) $entry->getId()] = self::movedWith($entry);
        }
        $reversed = $this->reversed([...array_keys($receipts), ...array_keys($waiting)]);
        $debits = $this->debits($dossier, array_keys($parties), $until, $waiting);
        $payments = $this->payments(array_keys($receipts));
        $found = [];
        $doubts = [];
        foreach ($receipts as $id => $lines) {
            if (isset($reversed[$id])) {
                continue;
            }
            // The invoices a payment names are the whole receipt's; otherwise each customer's line is read on its own.
            $parts = isset($payments[$id])
                ? [[array_sum(array_map(self::cashed(...), $lines)), $payments[$id], null]]
                : array_map(static fn (EntryLine $line): array => [self::cashed($line), ...self::settledBy($line, $debits[(int) $line->getThirdParty()?->getId()] ?? [], $waiting, $reversed, $opening)], $lines);
            if (0 !== $moves[$id]) {
                $other = self::otherVat($moves[$id], $parts, $waiting, $reversed);
                if (null !== $other && $this->creditedOtherwise($dossier, array_map(static fn (EntryLine $line): int => (int) $line->getThirdParty()?->getId(), $lines), $until)) {
                    $other = null;
                }
                if (\is_array($other)) {
                    $found[$id] = $other;
                } elseif (null !== $other) {
                    $doubts[$id] = $other;
                }
                continue;
            }
            $found[$id] = ['base' => 0, 'tax' => 0];
            foreach ($parts as [$received, $settled, $doubt]) {
                $left = self::leftBy($received, $settled, $waiting, $reversed);
                $found[$id]['base'] += $left['base'];
                $found[$id]['tax'] += $left['tax'];
                if (null !== $doubt) {
                    $doubts[$id] = $doubt;
                }
            }
        }
        $found = array_filter($found, static fn (array $left): bool => 0 !== $left['tax']);
        if ([] === $apart) {
            return ['left' => $found, 'doubts' => $doubts];
        }
        // The month's VAT moved by an entry of its own names nobody: it only shows what it does not cover.
        $covered = array_sum($apart) + \count($found) >= array_sum(array_column($found, 'tax'));

        return ['left' => [], 'doubts' => $covered ? [] : array_fill_keys(array_keys($apart), VatDoubt::MovedApart)];
    }

    /**
     * What a sum received on these invoices makes due, of the VAT that waits.
     *
     * @param list<int>             $settled
     * @param array<int, Waiting>   $waiting
     * @param array<int, true>      $reversed
     *
     * @return array{base: int, tax: int}
     */
    private static function leftBy(int $received, array $settled, array $waiting, array $reversed): array
    {
        ['base' => $base, 'tax' => $tax, 'total' => $total] = self::together($settled, $waiting, $reversed);
        if ($total <= 0) {
            return ['base' => 0, 'tax' => 0];
        }
        $paid = min($received, $total);

        return ['base' => self::share($base, $paid, $total), 'tax' => self::share($tax, $paid, $total)];
    }

    /**
     * A receipt that moved some VAT, against that of the invoices it pays: what it lacks (negative when it moved too
     * much) when they are paid whole, a doubt when a part of them is, null when it agrees or when nobody knows.
     *
     * @param list<array{int, list<int>, ?VatDoubt}> $parts
     * @param array<int, Waiting>                    $waiting
     * @param array<int, true>                       $reversed
     *
     * @return array{base: int, tax: int}|VatDoubt|null
     */
    private static function otherVat(int $moved, array $parts, array $waiting, array $reversed): array|VatDoubt|null
    {
        $base = $tax = 0;
        $tolerance = 1;
        $whole = true;
        foreach ($parts as [$received, $settled]) {
            if ([] === $settled || array_any($settled, static fn (int $id): bool => !isset($waiting[$id]) || isset($reversed[$id]))) {
                return null;
            }
            $all = self::together($settled, $waiting, $reversed);
            if ($all['total'] <= 0 || $received > $all['total']) {
                return null;
            }
            $whole = $whole && $received === $all['total'];
            $base += self::share($all['base'], $received, $all['total']);
            $tax += self::share($all['tax'], $received, $all['total']);
            $tolerance += \count($settled);
        }
        if (abs($tax - $moved) <= $tolerance) {
            return null;
        }

        return $whole && 0 !== $tax ? ['base' => self::share($base, $tax - $moved, $tax), 'tax' => $tax - $moved] : VatDoubt::OtherVatMoved;
    }

    /**
     * @param list<int>           $settled
     * @param array<int, Waiting> $waiting
     * @param array<int, true>    $reversed
     *
     * @return Waiting
     */
    private static function together(array $settled, array $waiting, array $reversed): array
    {
        $sum = ['base' => 0, 'tax' => 0, 'total' => 0];
        foreach ($settled as $id) {
            if (isset($waiting[$id]) && !isset($reversed[$id])) {
                foreach ($waiting[$id] as $key => $amount) {
                    $sum[$key] += $amount;
                }
            }
        }

        return $sum;
    }

    /**
     * The customers' lines of a validated receipt - money in, one customer or more credited (a remittance of
     * several cheques) -; none for any other entry, nor for one that settles more than its invoices (a discount, a bad
     * debt, an advance, a product).
     *
     * @return list<EntryLine>
     */
    private static function receiptLines(Entry $entry): array
    {
        if (!$entry->isValidated() || null !== $entry->getReversalOf()) {
            return [];
        }
        $money = $vat = $other = false;
        $customers = [];
        foreach ($entry->getLines() as $line) {
            $account = $line->getAccount()->getNumber();
            $vat = $vat || str_starts_with($account, '4457') || str_starts_with($account, '4458');
            $other = $other || 1 === preg_match('/^(4191|654|665|7)/', $account);
            $money = $money || ($line->getDebit()->isPositive() && 1 === preg_match('/^5[134]/', $account));
            if ($line->getCredit()->isPositive() && null !== $line->getThirdParty() && self::isCustomer($account)) {
                $customers[] = $line;
            }
        }

        return $money && !($vat && ($other || 0 === self::movedWith($entry))) ? $customers : [];
    }

    /** What a line credits a customer with, less the retention the same entry leaves them owing on 4117: not received yet. */
    private static function cashed(EntryLine $receipt): int
    {
        $retained = 0;
        foreach ($receipt->getEntry()->getLines() as $line) {
            $retained += $line->getThirdParty() === $receipt->getThirdParty() && str_starts_with($line->getAccount()->getNumber(), '4117') ? $line->getDebit()->cents : 0;
        }

        return $receipt->getCredit()->cents - $retained;
    }

    /**
     * Whether something else than money lowered what these customers owe - an advance taken off, a credit note -: their
     * invoices are no measure of the VAT a receipt moves any more.
     *
     * @param list<int> $parties
     */
    private function creditedOtherwise(Dossier $dossier, array $parties, \DateTimeImmutable $until): bool
    {
        return 0 < (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.dossier = :dossier')
            ->andWhere('e.state = :validated')
            ->andWhere('e.entryDate <= :until')
            ->andWhere('j.type NOT IN (:money)')
            ->andWhere('e.reversalOf IS NULL')
            ->andWhere('l.thirdParty IN (:parties)')
            ->andWhere('l.credit > 0')
            ->andWhere("a.number LIKE '411%'")
            ->setParameter('dossier', $dossier)
            ->setParameter('validated', EntryState::Validated)
            ->setParameter('until', $until)
            ->setParameter('money', [JournalType::Bank, JournalType::Cash])
            ->setParameter('parties', $parties)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** The VAT an entry moves from 445800 to 445710; 0 when it moves none, or not whole. */
    private static function movedWith(Entry $entry): int
    {
        $collected = $waiting = 0;
        foreach ($entry->getLines() as $line) {
            $number = $line->getAccount()->getNumber();
            $collected += str_starts_with($number, '4457') ? $line->getCredit()->cents - $line->getDebit()->cents : 0;
            $waiting += str_starts_with($number, '4458') ? $line->getDebit()->cents - $line->getCredit()->cents : 0;
        }

        return $collected === $waiting ? $collected : 0;
    }

    /**
     * The invoices a receipt typed by hand settles: those of its lettering, else the customer's when they
     * leave no doubt; and the doubt when they leave one.
     *
     * @param list<Billed>        $debits   what the customer was billed
     * @param array<int, Waiting> $waiting
     * @param array<int, true>    $reversed
     * @param bool                $opening  whether VAT was waiting in the à-nouveaux
     *
     * @return array{list<int>, ?VatDoubt}
     */
    private static function settledBy(EntryLine $receipt, array $debits, array $waiting, array $reversed, bool $opening): array
    {
        $opening = $opening && \in_array($receipt->getThirdParty()?->getCountry(), [null, 'FR', SaleNature::MONACO], true);
        $ids = static fn (array $some): array => array_values(array_unique(array_column($some, 'entry')));
        $waits = static fn (array $debit): bool => isset($waiting[$debit['entry']]);
        $old = static fn (array $debit): bool => $opening && $debit['opening'];
        $debits = array_values(array_filter($debits, static fn (array $debit): bool => !isset($reversed[$debit['entry']])));
        $letter = $receipt->getLetter();
        if (null !== $letter) {
            $account = $receipt->getAccount()->getNumber();
            $lettered = array_filter($debits, static fn (array $debit): bool => $debit['account'] === $account && $debit['letter'] === $letter);

            return [$ids($lettered), array_any($lettered, $old) ? VatDoubt::OpeningInvoice : null];
        }
        $open = array_values(array_filter($debits, static fn (array $debit): bool => null === $debit['letter']));
        $same = array_values(array_filter($open, static fn (array $debit): bool => $debit['amount'] === $receipt->getCredit()->cents));
        $candidates = [] === $same ? $open : $same;
        $alike = [] === $same || 1 >= \count(array_unique(array_map(static fn (array $debit): int => $waiting[$debit['entry']]['tax'] ?? 0, $same)));
        if ($alike && array_all($candidates, $waits)) {
            return [[] === $same ? $ids($open) : [$same[0]['entry']], null];
        }

        return [[], array_any($candidates, $waits) ? VatDoubt::SeveralInvoices : (array_any($candidates, $old) ? VatDoubt::OpeningInvoice : null)];
    }

    /** Whether the à-nouveaux brought VAT still to fall due. */
    private function openingWaits(Dossier $dossier, \DateTimeImmutable $until): bool
    {
        return 0 < (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.dossier = :dossier')
            ->andWhere('e.state = :validated')
            ->andWhere('e.entryDate <= :until')
            ->andWhere('j.type = :opening')
            ->andWhere("a.number LIKE '44580%'")
            ->andWhere('l.credit > 0')
            ->setParameter('dossier', $dossier)
            ->setParameter('validated', EntryState::Validated)
            ->setParameter('until', $until)
            ->setParameter('opening', JournalType::Opening)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The invoices of these customers whose VAT waits on 445800, with their base, that VAT and their total.
     *
     * @param list<int> $parties
     *
     * @return array<int, Waiting>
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
     * What these customers were billed, line by line, the à-nouveaux included: from the last ones on, whose lines
     * stand for the invoices of before - the invoice itself when the dossier still holds it, of the same customer and amount.
     *
     * @param list<int>           $parties
     * @param array<int, Waiting> $waiting
     *
     * @return array<int, list<Billed>> by customer
     */
    private function debits(Dossier $dossier, array $parties, \DateTimeImmutable $until, array $waiting): array
    {
        /** @var list<array{party: int|string, entry: int|string, account: string, amount: Money, letter: ?string, day: \DateTimeImmutable, journal: JournalType}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(l.thirdParty) AS party', 'IDENTITY(l.entry) AS entry', 'a.number AS account', 'l.debit AS amount', 'l.letter AS letter', 'e.entryDate AS day', 'j.type AS journal')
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
        $since = null;
        foreach ($rows as $row) {
            $since = JournalType::Opening === $row['journal'] ? $row['day'] : $since;
        }
        $before = [];
        $debits = [];
        foreach ($rows as $row) {
            [$party, $entry, $amount] = [(int) $row['party'], (int) $row['entry'], $row['amount']->cents];
            if (null !== $since && $row['day'] < $since) {
                if (isset($waiting[$entry])) {
                    $before[$party.'/'.$amount][] = $entry;
                }
                continue;
            }
            $opening = JournalType::Opening === $row['journal'];
            $invoice = $opening && isset($before[$party.'/'.$amount]) ? array_shift($before[$party.'/'.$amount]) : null;
            $debits[$party][] = ['entry' => $invoice ?? $entry, 'amount' => $amount, 'account' => $row['account'], 'letter' => $row['letter'], 'opening' => $opening && null === $invoice];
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
    public function reversed(array $entries): array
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

    /** The VAT moved from 445800 to 445710 by an entry with no customer - the whole month's, perhaps -, or null. */
    private static function movedAlone(Entry $entry): ?int
    {
        $collected = 0;
        $moves = $waiting = false;
        foreach ($entry->getLines() as $line) {
            $number = $line->getAccount()->getNumber();
            if (self::isCustomer($number)) {
                return null;
            }
            if (str_starts_with($number, '4457')) {
                $moves = true;
                $collected += $line->getCredit()->cents - $line->getDebit()->cents;
            }
            $waiting = $waiting || str_starts_with($number, '4458');
        }

        return $moves && $waiting && $entry->isValidated() ? $collected : null;
    }

    public static function isCustomer(string $account): bool
    {
        return str_starts_with($account, '411') || str_starts_with($account, '416');
    }

    private static function share(int $amount, int $paid, int $total): int
    {
        return BigRational::of($amount)->multipliedBy($paid)->dividedBy($total)->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
