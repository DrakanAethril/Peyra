<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Entity\Tax\VatFiling;
use App\Entity\Tax\VatReturn;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Enum\Tax\VatReturnState;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\DossierContext;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The assembly of a construction, month by month (lot 10, step 10.8a, conception § 17.5.3): once a month has its chunk
 * `operations` and its chunk `paie`, Peyra writes what the calendar owes - payroll, subscriptions, loans' installments,
 * cheques remitted, salaries and contributions, VAT paid and filed -, validates the brouillard by date, prepares and
 * liquidates the month's VAT and letters the settled invoices. Vasseur's January rewritten gives Vasseur's balances.
 */
final class DossierBuildAssemblyTest extends KernelTestCase
{
    private const string AT = '2026-12-09 10:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:batisseuse', 'batisseuse', 'Bâtisseuse', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    /**
     * Vasseur's January, assembled: the balances of fixtures/demo at 31/01 (DemoInstallCommandTest, operations-2026.md
     * § 2.5 as the payroll engine gives it) but two gaps the corpus explains - 512200 26,70 higher, December's debts of
     * the opening being the engine's (A-VERIFIER 10.4b, 110000 balancing them), and 445510 0,79 lower, Peyra's
     * liquidation declaring whole euros (758000) where fixtures/demo wrote the cents.
     */
    public function testVasseursJanuaryIsAssembled(): void
    {
        $build = $this->scenario('vasseur-janvier');
        $this->add($build, $this->json('vasseur-janvier', 'operations-2026-01'));
        self::assertSame([], $this->chunks($build)[3]->getAssembled(), 'Sans sa paie, janvier attend.');
        $this->add($build, $this->json('vasseur-janvier', 'paie-2026-01'));
        self::assertSame(['2026-01'], $this->chunks($build)[4]->getAssembled());

        $template = $this->template($build);
        self::assertSame('2026-01-31', $template->getDossierDate()->format('Y-m-d'), 'La date du dossier est remise.');
        $this->within($template, function () use ($template): void {
            $entries = $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template]);
            self::assertSame([], array_values(array_filter(array_map(static fn (Entry $entry): ?string => $entry->isValidated() ? null : $entry->getDocument(), $entries))), 'Tout janvier est validé.');

            $balances = self::balances($entries);
            self::assertSame(
                ['512100' => '31090.29', '512200' => '15121.71', '411000' => '112729.90', '416000' => '6840.00', '419100' => '0.00', '401000' => '-14140.80', '408100' => '0.00', '421000' => '0.00', '431000' => '-8764.76', '437100' => '-1841.79', '442100' => '-878.45', '445510' => '-8883.00', '445710' => '0.00', '445660' => '0.00', '445200' => '0.00', '486000' => '0.00', '428200' => '0.00', '511200' => '0.00', '110000' => '-3897.05', '758000' => '-0.79'],
                array_map(static fn (string $number): string => (string) ($balances[$number] ?? Money::zero())->toDecimal(), array_combine($numbers = ['512100', '512200', '411000', '416000', '419100', '401000', '408100', '421000', '431000', '437100', '442100', '445510', '445710', '445660', '445200', '486000', '428200', '511200', '110000', '758000'], $numbers)),
            );
            $revenue = Money::zero();
            foreach (['701000', '704000', '708500', '708800', '709100'] as $number) {
                $revenue = $revenue->minus($balances[$number] ?? Money::zero());
            }
            self::assertSame('78405.92', (string) $revenue->toDecimal(), 'Chiffre d’affaires de janvier.');

            // What the calendar owes, each on its day: the net salaries, December's contributions, December's VAT, the
            // loan's installment, the cheques remitted as Vasseur remits them.
            $days = [];
            foreach ($entries as $entry) {
                $days[$entry->getDocument()] = $entry->getEntryDate()->format('d/m').' '.$entry->getJournal()->getCode().' '.$entry->totalDebit()->toDecimal();
            }
            $days = array_intersect_key($days, array_flip(['COT-URSSAF-2025-12', 'ECH-E0001-31', 'PAIE-2026-01', 'PAS-2025-12', 'REM-0001', 'REM-0004', 'TVA-2025-12', 'TVA-2026-01', 'VIRSAL-2026-01']));
            ksort($days);
            self::assertSame([
                'COT-URSSAF-2025-12' => '15/01 BQ2 8736.03', 'ECH-E0001-31' => '31/01 BQ2 738.47', 'PAIE-2026-01' => '31/01 OD 29781.27', 'PAS-2025-12' => '15/01 BQ2 877.76',
                'REM-0001' => '09/01 BQ1 6678.00', 'REM-0004' => '28/01 BQ1 120.00', 'TVA-2025-12' => '19/01 BQ2 10614.00', 'TVA-2026-01' => '31/01 OD 12621.38', 'VIRSAL-2026-01' => '30/01 BQ2 17409.69',
            ], $days);
            self::assertSame([['164100', '666.64', '0.00'], ['661160', '71.83', '0.00'], ['512200', '0.00', '738.47']], self::lines($this->entry($template, 'ECH-E0001-31')));

            // Each journal numbered in the order of its days.
            $byJournal = [];
            foreach ($entries as $entry) {
                $byJournal[$entry->getJournal()->getCode()][$entry->getNumberLabel()] = $entry->getEntryDate()->format('Y-m-d');
            }
            foreach ($byJournal as $journal => $dates) {
                ksort($dates);
                $sorted = $dates;
                sort($sorted);
                self::assertSame($sorted, array_values($dates), 'Journal '.$journal.' numéroté dans l’ordre des jours.');
            }

            // January's return prepared at the month's end, its liquidation passed; December's was the opening's.
            $return = $this->entityManager->getRepository(VatReturn::class)->findOneBy(['dossier' => $template]);
            self::assertNotNull($return);
            self::assertSame(['2026-01-31', VatReturnState::Prepared], [$return->getPeriodEnd()->format('Y-m-d'), $return->getState()]);

            // Settled invoices lettered: the Girards' (invoice, imputation of their advance, cheque) and their advance;
            // an open invoice of the opening and its transfer; what is still open is not.
            self::assertSame([], $this->unlettered($template, '411000', 'C0019'));
            self::assertSame([], $this->unlettered($template, '419100', 'C0019'));
            self::assertSame([['FV-2026-0003', '12820.08', '0.00'], ['AV-2026-0001', '0.00', '158.98']], $this->unlettered($template, '411000', 'C0003'));
            self::assertSame([['AN-2026', '11040.00', '0.00'], ['AN-2026', '7380.00', '0.00'], ['FV-2026-0009', '8028.00', '0.00']], $this->unlettered($template, '411000', 'C0017'));
        });
    }

    /**
     * The corpus `mini` on its two months, its payroll sent first for January: January assembles with its chunk
     * `operations`, February with its `paie`; February's VAT is liquidated, January's filed on the 20th (a credit, nothing
     * paid), and what the end state leaves from 20/02 stays in the brouillard.
     */
    public function testTheMiniCorpusAssemblesItsTwoMonths(): void
    {
        $build = $this->scenario('mini');
        foreach (['paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $this->add($build, $this->json('mini', $chunk));
        }
        self::assertSame([[], ['2026-01'], [], ['2026-02']], array_map(static fn (DossierBuildChunk $chunk): array => $chunk->getAssembled(), \array_slice($this->chunks($build), 3)));

        $template = $this->template($build);
        $this->within($template, function () use ($template): void {
            $entries = $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template], ['entryDate' => 'ASC', 'id' => 'ASC']);
            self::assertSame(['VIR-MV-26-0004', 'BQ1-260228', 'PAIE-2026-02', 'VIRSAL-2026-02', 'TVA-2026-02'], array_values(array_filter(array_map(static fn (Entry $entry): ?string => $entry->isValidated() ? null : $entry->getDocument(), $entries))), 'Le brouillard à partir du 20/02.');
            self::assertSame([], array_values(array_filter($entries, static fn (Entry $entry): bool => !$entry->isValidated() && $entry->getEntryDate() < new \DateTimeImmutable('2026-02-20'))));

            $filing = $this->entityManager->getRepository(VatFiling::class)->findOneBy([]);
            self::assertNotNull($filing);
            self::assertSame(['2026-01-31', '2026-02-20', 0, VatReturnState::Filed], [$filing->getVatReturn()->getPeriodEnd()->format('Y-m-d'), $filing->getFiledOn()->format('Y-m-d'), $filing->getAmountDue(), $filing->getVatReturn()->getState()]);
            self::assertSame('2026-02-15', $this->entry($template, 'COT-URSSAF-2026-01')->getEntryDate()->format('Y-m-d'));

            // The opening's invoice and its transfer lettered; February's payment, in the brouillard, not yet.
            self::assertSame([['FV-2026-0001', '759.60', '0.00'], ['FV-2026-0002', '708.96', '0.00']], $this->unlettered($template, '411000', 'C0001'));
            self::assertSame([['MV-26-0004', '0.00', '780.70'], ['MV-26-0019', '0.00', '852.52']], $this->unlettered($template, '401000', 'F0001'));
        });
        self::assertSame('2026-02-28', $this->template($build)->getDossierDate()->format('Y-m-d'));
    }

    /** @return list<array{0: string, 1: string, 2: string}> the validated lines of a third party on an account still unlettered: pièce, debit, credit */
    private function unlettered(Dossier $template, string $account, string $party): array
    {
        $out = [];
        foreach ($this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template], ['entryDate' => 'ASC', 'id' => 'ASC']) as $entry) {
            foreach ($entry->getLines() as $line) {
                if ($entry->isValidated() && null === $line->getLetter() && $account === $line->getAccount()->getNumber() && $party === $line->getThirdParty()?->getCode()) {
                    $out[] = [$entry->getDocument(), (string) $line->getDebit()->toDecimal(), (string) $line->getCredit()->toDecimal()];
                }
            }
        }

        return $out;
    }

    /**
     * @param list<Entry> $entries
     *
     * @return array<array-key, Money> by account (a numeric key once an integer), debit positive
     */
    private static function balances(array $entries): array
    {
        $balances = [];
        foreach ($entries as $entry) {
            foreach ($entry->getLines() as $line) {
                $number = $line->getAccount()->getNumber();
                $balances[$number] = ($balances[$number] ?? Money::zero())->plus($line->getDebit())->minus($line->getCredit());
            }
        }

        return $balances;
    }

    /** A construction of the corpus with its chunks `societe`, `ouverture` and `scenario` installed. */
    private function scenario(string $corpus): DossierBuild
    {
        $build = $this->builds()->create($this->teacher, $this->json($corpus, 'societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        $this->add($build, $this->json($corpus, 'ouverture'));
        $this->add($build, $this->json($corpus, 'scenario'));

        return $build;
    }

    private function add(DossierBuild $build, string $json): void
    {
        $chunk = $this->builds()->add($this->teacher, $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);
        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[$chunk->getRank() - 1]->getState(), (string) $this->chunks($build)[$chunk->getRank() - 1]->getFailure());
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    private function builds(): DossierBuilds
    {
        return self::getContainer()->get(DossierBuilds::class);
    }

    private function build(DossierBuild $build): DossierBuild
    {
        return $this->entityManager->find(DossierBuild::class, $build->getId()) ?? throw new \LogicException('The construction.');
    }

    private function template(DossierBuild $build): Dossier
    {
        return $this->entityManager->find(Dossier::class, $build->getTemplate()->getId()) ?? throw new \LogicException('The template.');
    }

    /** @return list<DossierBuildChunk> */
    private function chunks(DossierBuild $build): array
    {
        return self::getContainer()->get(DossierBuildChunkRepository::class)->findByBuild($this->build($build));
    }

    private function json(string $corpus, string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/Build/'.$corpus.'/'.$chunk.'.json');
    }

    private function entry(Dossier $template, string $document): Entry
    {
        return $this->entityManager->getRepository(Entry::class)->findOneBy(['dossier' => $template, 'document' => $document]) ?? throw new \LogicException('No entry '.$document.'.');
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function within(Dossier $template, \Closure $work): mixed
    {
        return self::getContainer()->get(DossierContext::class)->within($template, $work);
    }

    /** @return list<array{0: string, 1: string, 2: string}> account, debit, credit */
    private static function lines(Entry $entry): array
    {
        return array_map(static fn (EntryLine $line): array => [$line->getAccount()->getNumber(), (string) $line->getDebit()->toDecimal(), (string) $line->getCredit()->toDecimal()], $entry->getLines());
    }
}
