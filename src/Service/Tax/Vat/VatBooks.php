<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Banking\Payment;
use App\Entity\Dossier\Dossier;
use App\Enum\Accounting\JournalType;
use App\Service\Regulatory\RegulatorySnapshot;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the VAT return reads from the books (step 3.1a): the entries of a period, validated or in the
 * brouillard, as `VatEntryFact`s - their lines' accounts and amounts and their third parties' country -,
 * the à-nouveaux left out; for a payment that makes VAT on receipts due, the rates of the invoices it
 * settles; for a receipt that left its invoice's VAT waiting, what it should have made due (VatLeftWaiting); what
 * the books cannot settle about an entry (VatDoubt). Also the millésime's rates and member states. Read inside the dossier's context.
 */
final readonly class VatBooks
{
    public function __construct(private EntityManagerInterface $entityManager, private VatLeftWaiting $leftWaiting, private VatDoubts $doubts)
    {
    }

    /** @return list<VatEntryFact> */
    public function facts(Dossier $dossier, VatPeriod $period, RegulatorySnapshot $regulatory, bool $servicesOnDebits = false): array
    {
        /** @var list<Entry> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('e', 'l', 'a', 'j', 't')
            ->from(Entry::class, 'e')
            ->join('e.journal', 'j')
            ->join('e.lines', 'l')
            ->join('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->where('e.dossier = :dossier')
            ->andWhere('e.entryDate BETWEEN :start AND :end')
            ->andWhere('j.type <> :opening')
            ->setParameter('dossier', $dossier)
            ->setParameter('start', $period->start)
            ->setParameter('end', $period->end)
            ->setParameter('opening', JournalType::Opening)
            ->orderBy('e.entryDate')
            ->addOrderBy('e.id')
            ->getQuery()
            ->getResult();
        $rates = self::rates($regulatory);
        ['left' => $leftWaiting, 'doubts' => $doubts] = $this->leftWaiting->of($dossier, $entries, $period->end);
        $doubts += $this->doubts->of($dossier, $entries, $period->end, $servicesOnDebits);
        $facts = [];
        foreach ($entries as $entry) {
            $fact = self::fact($entry);
            $left = $leftWaiting[$fact->entryId] ?? null;
            $doubt = $doubts[$fact->entryId] ?? null;
            $moves = self::movesVatOnReceipts($fact);
            if (null !== $left || null !== $doubt || $moves) {
                $fact = new VatEntryFact($fact->entryId, $fact->journal, $fact->date, $fact->document, $fact->label, $fact->lines, $fact->validated, $moves ? $this->settledRates($entry, $rates) : [], $fact->validatedOn, $left['base'] ?? 0, $left['tax'] ?? 0, $doubt);
            }
            $facts[] = $fact;
        }

        return $facts;
    }

    /**
     * The validated entries of a period that have a line on a third party of one of these countries (the
     * à-nouveaux left out), and each entry's third party: what the DES is read from (step 9C.4).
     *
     * @param list<string> $countries
     *
     * @return array{list<VatEntryFact>, array<int, array{id: int, name: string, vatNumber: ?string}>}
     */
    public function salesTo(Dossier $dossier, \DateTimeImmutable $from, \DateTimeImmutable $to, array $countries): array
    {
        if ([] === $countries) {
            return [[], []];
        }
        $abroad = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(x.entry)')
            ->from(EntryLine::class, 'x')
            ->join('x.thirdParty', 'y')
            ->where('y.country IN (:countries)')
            ->getDQL();
        $query = $this->entityManager->createQueryBuilder();
        /** @var list<Entry> $entries */
        $entries = $query
            ->select('e', 'l', 'a', 'j', 't')
            ->from(Entry::class, 'e')
            ->join('e.journal', 'j')
            ->join('e.lines', 'l')
            ->join('l.account', 'a')
            ->leftJoin('l.thirdParty', 't')
            ->where('e.dossier = :dossier')
            ->andWhere('e.entryDate BETWEEN :start AND :end')
            ->andWhere('j.type <> :opening')
            ->andWhere($query->expr()->in('e.id', $abroad))
            ->setParameter('dossier', $dossier)
            ->setParameter('start', $from)
            ->setParameter('end', $to)
            ->setParameter('opening', JournalType::Opening)
            ->setParameter('countries', $countries)
            ->orderBy('e.entryDate')
            ->addOrderBy('e.id')
            ->getQuery()
            ->getResult();
        $facts = [];
        $customers = [];
        foreach ($entries as $entry) {
            $facts[] = self::fact($entry);
            foreach ($entry->getLines() as $line) {
                $party = $line->getThirdParty();
                if (null !== $party) {
                    $customers[(int) $entry->getId()] = ['id' => (int) $party->getId(), 'name' => $party->getName(), 'vatNumber' => $party->getVatNumber()];
                    break;
                }
            }
        }

        return [$facts, $customers];
    }

    /** @return array<string, BigDecimal> rate key => fraction */
    public static function rates(RegulatorySnapshot $regulatory): array
    {
        $rates = [];
        $tree = $regulatory->value('fiscal.vat.rates')->getTree();
        foreach (\is_array($tree) ? array_keys($tree) : [] as $key) {
            $rates[(string) $key] = $regulatory->rate('fiscal.vat.rates', (string) $key);
        }

        return $rates;
    }

    /** @return list<string> */
    public static function euCountries(RegulatorySnapshot $regulatory): array
    {
        $tree = $regulatory->value('fiscal.vat.eu_member_states')->getTree();

        return \is_array($tree) ? array_values(array_filter($tree, 'is_string')) : [];
    }

    /** An entry as the VAT reading reads it (also the e-reporting's reading of a foreign purchase, step 6.3h). */
    public static function fact(Entry $entry): VatEntryFact
    {
        return new VatEntryFact(
            (int) $entry->getId(),
            $entry->getJournal()->getCode(),
            $entry->getEntryDate(),
            $entry->getDocument(),
            $entry->getLabel(),
            array_map(static fn (EntryLine $line): VatLineFact => new VatLineFact(
                $line->getAccount()->getNumber(),
                $line->getDebit()->jsonSerialize(),
                $line->getCredit()->jsonSerialize(),
                $line->getThirdParty()?->getCountry(),
                $line->getThirdParty()?->isIndividual() ?? false,
            ), $entry->getLines()),
            $entry->isValidated(),
            [],
            $entry->getValidatedOn(),
        );
    }

    private static function movesVatOnReceipts(VatEntryFact $fact): bool
    {
        $pending = false;
        $collected = false;
        foreach ($fact->lines as $line) {
            $pending = $pending || (str_starts_with($line->account, '4458') && $line->debit > 0);
            $collected = $collected || (str_starts_with($line->account, '4457') && $line->credit > 0);
        }

        return $pending && $collected;
    }

    /**
     * @param array<string, BigDecimal> $rates
     *
     * @return list<string>
     */
    private function settledRates(Entry $entry, array $rates): array
    {
        $payment = $this->entityManager->getRepository(Payment::class)->findOneBy(['entry' => $entry]);
        if (null === $payment) {
            return [];
        }
        $found = [];
        foreach ($payment->getAllocations() as $allocation) {
            array_push($found, ...VatEntryReading::receiptRates(self::fact($allocation->getInvoice()), $rates));
        }

        return array_values(array_unique($found));
    }
}
