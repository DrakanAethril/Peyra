<?php

declare(strict_types=1);

namespace App\Service\Accounting\Control;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Accounting\EntryState;
use App\Enum\Accounting\JournalType;
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\ThirdParty\ThirdPartyRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Regulatory\RegulatoryReader;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads what the coherence controls need (step 5.7) in the exercise of the dossier's date, brouillard
 * included - the balances at the dossier's date, the numbers, the pièces and the VAT lines of the
 * purchase and sale journals, the third parties - in a fixed number of queries through the ORM (the
 * dossier's filter applies), and hands each to its pure CoherenceChecks function.
 */
final readonly class CoherenceReader
{
    /** The VAT rates of the millésime, by the name `fiscal.vat.rates` gives each. */
    private const array RATES = ['normal', 'intermediate', 'reduced', 'super_reduced'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExerciseRepository $exercises,
        private ThirdPartyRepository $thirdParties,
        private LedgerReader $ledger,
        private RegulatoryReader $regulatory,
    ) {
    }

    public function read(Dossier $dossier): CoherenceReport
    {
        $at = $dossier->getDossierDate();
        $exercise = $this->exercises->findAt($dossier, $at);
        if (null === $exercise) {
            return new CoherenceReport('Aucun exercice ne contient la date du dossier : il n’y a rien à contrôler.');
        }
        $start = $exercise->getStartsOn();

        $accounts = [];
        foreach ($this->ledger->trialBalance($dossier, $start, $at, EntryScope::WithDrafts) as $row) {
            $accounts[] = ['number' => $row->account->getNumber(), 'label' => $row->account->getLabel(), 'balance' => $row->totals->balance()];
        }
        $totals = $this->ledger->thirdPartyTotals($dossier, $start, $at, EntryScope::WithDrafts);
        $balances = [];
        $people = [];
        foreach ($this->thirdParties->findByDossier($dossier) as $one) {
            $people[] = ['code' => $one->getCode(), 'name' => $one->getName(), 'kind' => $one->getKind(), 'siren' => $one->getSiren()];
            $found = $totals[(int) $one->getId()] ?? null;
            if (null !== $found) {
                $balances[] = ['code' => $one->getCode(), 'name' => $one->getName(), 'kind' => $one->getKind(), 'balance' => $found->balance()];
            }
        }

        return new CoherenceReport(null, $exercise, $at, [
            CoherenceChecks::balances($accounts),
            CoherenceChecks::thirdPartyBalances($balances),
            CoherenceChecks::numbering($this->numbers($exercise)),
            CoherenceChecks::documents($this->documents($exercise)),
            CoherenceChecks::vat($this->vatEntries($exercise), $this->rates($exercise->getDossier(), $at)),
            CoherenceChecks::duplicates($people),
        ]);
    }

    /** @return list<array{journal: string, exercise: string, number: int}> */
    private function numbers(Exercise $exercise): array
    {
        $rows = self::arrays($this->entityManager->createQueryBuilder()
            ->select('j.code AS journal', 'e.number AS number')
            ->from(Entry::class, 'e')
            ->join('e.journal', 'j')
            ->where('e.exercise = :exercise')
            ->andWhere('e.state = :validated')
            ->andWhere('e.number IS NOT NULL')
            ->setParameter('exercise', $exercise)
            ->setParameter('validated', EntryState::Validated)
            ->getQuery()->getScalarResult());
        $numbers = [];
        foreach ($rows as $row) {
            $numbers[] = ['journal' => self::text($row['journal'] ?? null), 'exercise' => $exercise->getCode(), 'number' => self::integer($row['number'] ?? null)];
        }

        return $numbers;
    }

    /** @return list<array{id: int, journal: string, sales: bool, document: string, thirdParty: ?string, reversal: bool, reversed: bool}> */
    private function documents(Exercise $exercise): array
    {
        $rows = self::arrays($this->entityManager->createQueryBuilder()
            ->select('e.id AS id', 'j.code AS journal', 'j.type AS type', 'e.document AS document', 'e.origin AS origin', 'IDENTITY(e.reversalOf) AS reversalOf')
            ->from(Entry::class, 'e')
            ->join('e.journal', 'j')
            ->where('e.exercise = :exercise')
            ->andWhere('j.type IN (:types)')
            ->setParameter('exercise', $exercise)
            ->setParameter('types', [JournalType::Purchases, JournalType::Sales])
            ->orderBy('e.entryDate', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()->getScalarResult());
        $reversed = [];
        foreach ($rows as $row) {
            if (null !== ($row['reversalOf'] ?? null)) {
                $reversed[self::integer($row['reversalOf'])] = true;
            }
        }
        $parties = [];
        foreach (self::arrays($this->entityManager->createQueryBuilder()
            ->select('IDENTITY(l.entry) AS entry', 't.code AS code')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('l.thirdParty', 't')
            ->where('e.exercise = :exercise')
            ->setParameter('exercise', $exercise)
            ->orderBy('l.position', 'ASC')
            ->getQuery()->getScalarResult()) as $row) {
            $parties[self::integer($row['entry'] ?? null)] ??= self::text($row['code'] ?? null);
        }

        $entries = [];
        foreach ($rows as $row) {
            $id = self::integer($row['id'] ?? null);
            $entries[] = [
                'id' => $id,
                'journal' => self::text($row['journal'] ?? null),
                'sales' => self::enumValue($row['type'] ?? null) === JournalType::Sales->value,
                'document' => self::text($row['document'] ?? null),
                'thirdParty' => $parties[$id] ?? null,
                'reversal' => self::enumValue($row['origin'] ?? null) === EntryOrigin::Reversal->value,
                'reversed' => isset($reversed[$id]),
            ];
        }

        return $entries;
    }

    /** @return list<array{id: int, label: string, lines: list<array{0: string, 1: Money}>}> */
    private function vatEntries(Exercise $exercise): array
    {
        $rows = self::arrays($this->entityManager->createQueryBuilder()
            ->select('e.id AS id', 'j.code AS journal', 'e.document AS document', 'a.number AS number', 'SUM(l.debit) AS debit', 'SUM(l.credit) AS credit')
            ->from(EntryLine::class, 'l')
            ->join('l.entry', 'e')
            ->join('e.journal', 'j')
            ->join('l.account', 'a')
            ->where('e.exercise = :exercise')
            ->andWhere('j.type IN (:types)')
            ->setParameter('exercise', $exercise)
            ->setParameter('types', [JournalType::Purchases, JournalType::Sales])
            ->groupBy('e.id', 'j.code', 'e.document', 'a.number')
            ->orderBy('e.id', 'ASC')
            ->getQuery()->getScalarResult());
        $entries = [];
        foreach ($rows as $row) {
            $id = self::integer($row['id'] ?? null);
            $entries[$id] ??= ['id' => $id, 'label' => self::text($row['journal'] ?? null).' · '.self::text($row['document'] ?? null), 'lines' => []];
            $entries[$id]['lines'][] = [self::text($row['number'] ?? null), Money::cents(self::integer($row['debit'] ?? null) - self::integer($row['credit'] ?? null))];
        }

        return array_values($entries);
    }

    /** @return list<BigDecimal> */
    private function rates(Dossier $dossier, \DateTimeImmutable $at): array
    {
        $snapshot = $this->regulatory->of($dossier)->at($at);
        if (!$snapshot->has('fiscal.vat.rates')) {
            return [];
        }
        $rates = [];
        foreach (self::RATES as $name) {
            $rates[] = $snapshot->decimal('fiscal.vat.rates', $name);
        }

        return $rates;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function enumValue(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : self::text($value);
    }

    private static function integer(mixed $value): int
    {
        return \is_int($value) || (\is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }

    /**
     * The rows of a scalar result, each an array.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function arrays(mixed $rows): array
    {
        $arrays = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (\is_array($row)) {
                $arrays[] = $row;
            }
        }

        return $arrays;
    }
}
