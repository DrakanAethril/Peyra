<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Accounting\EntryLine;
use App\Entity\Analytics\AnalyticAccountSetting;
use App\Entity\Analytics\AnalyticAllocation;
use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticMovementLine;
use App\Entity\Analytics\AnalyticSection;
use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\EntryState;
use App\Enum\Analytics\AnalyticMovementKind;
use App\Repository\Analytics\AnalyticSectionRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * The analytic accounting's readings (lot 5, step 5.1), aggregate queries over the lines' shares
 * and the analytic operations of an axis, like LedgerReader over the lines - nothing stored: the
 * analytic balance (charges and products per section and account), the analytic ledger of a
 * section, and the figures of the reconciliation with the general accounting. A window of days
 * and an EntryScope, as the general editions; analytic operations count whatever the scope.
 */
final readonly class AnalyticReader
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnalyticSectionRepository $sections,
    ) {
    }

    /** @return list<AnalyticBalanceSection> the axis's sections that move in the window, by code */
    public function balance(AnalyticAxis $axis, \DateTimeImmutable $from, \DateTimeImmutable $to, EntryScope $scope): array
    {
        /** @var array<int, array<string, AnalyticBalanceLine>> $lines by section id, by account */
        $lines = [];
        $query = $this->allocations($axis, $from, $to, $scope)
            ->select('IDENTITY(a.section) AS section, acc.number AS number, acc.label AS label', 'SUM(CASE WHEN l.debit > 0 THEN a.amount ELSE 0 END) AS debit', 'SUM(CASE WHEN l.credit > 0 THEN a.amount ELSE 0 END) AS credit')
            ->groupBy('a.section, acc.number, acc.label');
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $number = self::text($row, 'number');
            $net = Money::cents(self::integer($row, 'debit') - self::integer($row, 'credit'));
            $charge = str_starts_with($number, '6');
            self::add($lines, self::integer($row, 'section'), '#'.$number, $number, self::text($row, 'label'), $charge ? $net : Money::zero(), $charge ? Money::zero() : $net->negated());
        }
        $query = $this->movementLines($axis, $from, $to)
            ->select('IDENTITY(ml.section) AS section, m.kind AS kind, acc.number AS number, acc.label AS label, SUM(ml.amount) AS amount')
            ->groupBy('ml.section, m.kind, acc.number, acc.label');
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $kind = AnalyticMovementKind::from(self::text($row, 'kind'));
            $number = self::text($row, 'number');
            $amount = Money::cents(self::integer($row, 'amount'));
            $key = AnalyticMovementKind::Reallocation === $kind ? '#'.$number : $kind->value.$number;
            $label = match ($kind) {
                AnalyticMovementKind::Reallocation => self::text($row, 'label'),
                AnalyticMovementKind::Supplementary => 'Charges supplétives',
                AnalyticMovementKind::IncorporationDifference => 'Différences d’incorporation'.('' === $number ? '' : ' · '.$number),
            };
            self::add($lines, self::integer($row, 'section'), $key, AnalyticMovementKind::Reallocation === $kind ? $number : null, $label, $amount, Money::zero());
        }

        $balance = [];
        foreach ($this->sections->findBy(['axis' => $axis], ['code' => 'ASC']) as $section) {
            $own = $lines[(int) $section->getId()] ?? [];
            if ([] === $own) {
                continue;
            }
            uasort($own, static fn (AnalyticBalanceLine $a, AnalyticBalanceLine $b): int => [null === $a->account, $a->account ?? $a->label] <=> [null === $b->account, $b->account ?? $b->label]);
            $balance[] = new AnalyticBalanceSection($section, array_values($own));
        }

        return $balance;
    }

    /**
     * The analytic ledger of a section: its shares of lines and its operations in date order, with
     * the running balance (charges in the debit).
     *
     * @return list<AnalyticLedgerRow>
     */
    public function ledger(AnalyticSection $section, \DateTimeImmutable $from, \DateTimeImmutable $to, EntryScope $scope): array
    {
        $rows = [];
        $query = $this->allocations($section->getAxis(), $from, $to, $scope)
            ->select('a.amount AS amount, a.rate AS rate, l.debit AS lineDebit, l.label AS label, l.position AS position, e.id AS entry, e.entryDate AS day, e.document AS document, j.code AS journal, acc.number AS number')
            ->join('e.journal', 'j')
            ->andWhere('a.section = :section')
            ->setParameter('section', $section);
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $amount = Money::cents(self::integer($row, 'amount'));
            $debit = self::integer($row, 'lineDebit') > 0;
            $rows[] = [self::text($row, 'day'), self::integer($row, 'entry'), self::integer($row, 'position'), new AnalyticLedgerRow(
                new \DateTimeImmutable(self::text($row, 'day')),
                self::text($row, 'journal').' · '.self::text($row, 'document'),
                self::integer($row, 'entry'),
                self::text($row, 'number'),
                self::text($row, 'label'),
                FrenchFormat::percent(BigDecimal::of(self::text($row, 'rate'))),
                $debit ? $amount : Money::zero(),
                $debit ? Money::zero() : $amount,
                Money::zero(),
            )];
        }
        $query = $this->movementLines($section->getAxis(), $from, $to)
            ->select('ml.amount AS amount, m.id AS id, m.kind AS kind, m.label AS label, m.movementDate AS day, acc.number AS number')
            ->andWhere('ml.section = :section')
            ->setParameter('section', $section);
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $amount = Money::cents(self::integer($row, 'amount'));
            $number = self::text($row, 'number');
            $rows[] = [self::text($row, 'day'), \PHP_INT_MAX, self::integer($row, 'id'), new AnalyticLedgerRow(
                new \DateTimeImmutable(self::text($row, 'day')),
                AnalyticMovementKind::from(self::text($row, 'kind'))->label(),
                null,
                '' === $number ? null : $number,
                self::text($row, 'label'),
                '',
                $amount->isNegative() ? Money::zero() : $amount,
                $amount->isNegative() ? $amount->negated() : Money::zero(),
                Money::zero(),
            )];
        }
        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $balance = Money::zero();
        $ledger = [];
        foreach ($rows as [, , , $row]) {
            $balance = $balance->plus($row->debit)->minus($row->credit);
            $ledger[] = new AnalyticLedgerRow($row->date, $row->reference, $row->entry, $row->account, $row->label, $row->rate, $row->debit, $row->credit, $balance);
        }

        return $ledger;
    }

    /** What the reconciliation of the axis with the general accounting reads over the window. */
    public function reconciliation(Dossier $dossier, AnalyticAxis $axis, \DateTimeImmutable $from, \DateTimeImmutable $to, EntryScope $scope): ReconciliationFigures
    {
        $general = $this->entityManager->createQueryBuilder()
            ->select('SUBSTRING(acc.number, 1, 1) AS cls', 'CASE WHEN s.nonIncorporable = true THEN 1 ELSE 0 END AS excluded', 'SUM(l.debit) AS debit', 'SUM(l.credit) AS credit')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('l.account', 'acc')
            ->leftJoin(AnalyticAccountSetting::class, 's', 'WITH', 's.account = acc')
            ->andWhere('acc.number LIKE :six OR acc.number LIKE :seven')
            ->setParameter('six', '6%')
            ->setParameter('seven', '7%')
            ->groupBy('cls, excluded');
        $this->narrow($general, $dossier, $from, $to, $scope);
        $charges = $excludedCharges = $products = $excludedProducts = Money::zero();
        foreach ($general->getQuery()->getScalarResult() as $row) {
            $net = Money::cents(self::integer($row, 'debit') - self::integer($row, 'credit'));
            $excluded = 1 === self::integer($row, 'excluded');
            if ('6' === self::text($row, 'cls')) {
                $charges = $charges->plus($net);
                $excludedCharges = $excluded ? $excludedCharges->plus($net) : $excludedCharges;
            } else {
                $products = $products->minus($net);
                $excludedProducts = $excluded ? $excludedProducts->minus($net) : $excludedProducts;
            }
        }

        $ventilatedCharges = $ventilatedProducts = Money::zero();
        $query = $this->allocations($axis, $from, $to, $scope)
            ->select('SUBSTRING(acc.number, 1, 1) AS cls', 'SUM(CASE WHEN l.debit > 0 THEN a.amount ELSE 0 - a.amount END) AS net')
            ->groupBy('cls');
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $net = Money::cents(self::integer($row, 'net'));
            if ('6' === self::text($row, 'cls')) {
                $ventilatedCharges = $ventilatedCharges->plus($net);
            } else {
                $ventilatedProducts = $ventilatedProducts->minus($net);
            }
        }

        $byKind = [];
        $query = $this->movementLines($axis, $from, $to)->select('m.kind AS kind, SUM(ml.amount) AS amount')->groupBy('m.kind');
        foreach ($query->getQuery()->getScalarResult() as $row) {
            $byKind[self::text($row, 'kind')] = Money::cents(self::integer($row, 'amount'));
        }

        return new ReconciliationFigures(
            $charges,
            $excludedCharges,
            $products,
            $excludedProducts,
            $ventilatedCharges,
            $ventilatedProducts,
            $byKind[AnalyticMovementKind::Reallocation->value] ?? Money::zero(),
            $byKind[AnalyticMovementKind::Supplementary->value] ?? Money::zero(),
            $byKind[AnalyticMovementKind::IncorporationDifference->value] ?? Money::zero(),
        );
    }

    private function allocations(AnalyticAxis $axis, \DateTimeImmutable $from, \DateTimeImmutable $to, EntryScope $scope): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()
            ->from(AnalyticAllocation::class, 'a')
            ->join('a.line', 'l')
            ->join('l.entry', 'e')
            ->join('l.account', 'acc')
            ->join('a.section', 'sec')
            ->andWhere('sec.axis = :axis')
            ->setParameter('axis', $axis);
        $this->narrow($query, $axis->getDossier(), $from, $to, $scope);

        return $query;
    }

    private function movementLines(AnalyticAxis $axis, \DateTimeImmutable $from, \DateTimeImmutable $to): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->from(AnalyticMovementLine::class, 'ml')
            ->join('ml.movement', 'm')
            ->join('ml.section', 'sec')
            ->leftJoin('m.account', 'acc')
            ->andWhere('sec.axis = :axis')
            ->andWhere('m.movementDate >= :from')
            ->andWhere('m.movementDate <= :to')
            ->setParameter('axis', $axis)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'));
    }

    private function narrow(QueryBuilder $query, Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to, EntryScope $scope): void
    {
        $query->andWhere('l.dossier = :dossier')
            ->andWhere('e.entryDate >= :from')
            ->andWhere('e.entryDate <= :to')
            ->setParameter('dossier', $dossier)
            ->setParameter('from', $from->format('Y-m-d'))
            ->setParameter('to', $to->format('Y-m-d'));
        if (EntryScope::Validated === $scope) {
            $query->andWhere('e.state = :validated')->setParameter('validated', EntryState::Validated);
        }
    }

    /** @param array<int, array<string, AnalyticBalanceLine>> $lines */
    private static function add(array &$lines, int $section, string $key, ?string $account, string $label, Money $charges, Money $products): void
    {
        $known = $lines[$section][$key] ?? null;
        $lines[$section][$key] = null === $known
            ? new AnalyticBalanceLine($account, $label, $charges, $products)
            : new AnalyticBalanceLine($known->account, $known->label, $known->charges->plus($charges), $known->products->plus($products));
    }

    private static function integer(mixed $row, string $key): int
    {
        $value = \is_array($row) ? ($row[$key] ?? null) : null;

        return match (true) {
            \is_int($value) => $value,
            \is_string($value) && 1 === preg_match('/^-?\d+$/', $value) => (int) $value,
            default => 0,
        };
    }

    private static function text(mixed $row, string $key): string
    {
        $value = \is_array($row) ? ($row[$key] ?? null) : null;

        return match (true) {
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
