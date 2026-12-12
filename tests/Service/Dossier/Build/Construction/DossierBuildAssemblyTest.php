<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Entry;
use App\Entity\Accounting\EntryLine;
use App\Entity\Banking\BankStatement;
use App\Entity\Banking\BankStatementLine;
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
     * `operations`, February with its `paie`; January's VAT is filed on the 20th (a credit, nothing paid), and the end
     * state is the scenario's: the brouillard from 20/02, February's VAT left, the statements reconciled before 16/02 -
     * January's validated, February's pointed to the 15th, its line `booked: false` to enter. The report reads the
     * ledger's cash and result (step 10.8b): a cash target and a result target given to the test's scenario.
     */
    public function testTheMiniCorpusAssemblesItsTwoMonths(): void
    {
        $build = $this->scenario('mini', ['scenario' => static function (array $scenario): array {
            $scenario['targets'][0]['cash'] = [['bank' => '512110', 'amount' => '12000.00']];
            $scenario['result_target'] = '-100.00';

            return $scenario;
        }]);
        foreach (['paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $this->add($build, $this->json('mini', $chunk));
        }
        self::assertSame([[], ['2026-01'], [], ['2026-02']], array_map(static fn (DossierBuildChunk $chunk): array => $chunk->getAssembled(), \array_slice($this->chunks($build), 3)));

        $template = $this->template($build);
        $this->within($template, function () use ($template): void {
            $entries = $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template], ['entryDate' => 'ASC', 'id' => 'ASC']);
            self::assertSame(['VIR-MV-26-0004', 'BQ1-260228', 'PAIE-2026-02', 'VIRSAL-2026-02'], array_values(array_filter(array_map(static fn (Entry $entry): ?string => $entry->isValidated() ? null : $entry->getDocument(), $entries))), 'Le brouillard à partir du 20/02.');
            self::assertSame([], array_values(array_filter($entries, static fn (Entry $entry): bool => !$entry->isValidated() && $entry->getEntryDate() < new \DateTimeImmutable('2026-02-20'))));

            $filing = $this->entityManager->getRepository(VatFiling::class)->findOneBy([]);
            self::assertNotNull($filing);
            self::assertSame(['2026-01-31', '2026-02-20', 0, VatReturnState::Filed], [$filing->getVatReturn()->getPeriodEnd()->format('Y-m-d'), $filing->getFiledOn()->format('Y-m-d'), $filing->getAmountDue(), $filing->getVatReturn()->getState()]);
            self::assertSame('2026-02-15', $this->entry($template, 'COT-URSSAF-2026-01')->getEntryDate()->format('Y-m-d'));

            // The opening's invoice and its transfer lettered; February's payment, in the brouillard, not yet.
            self::assertSame([['FV-2026-0001', '759.60', '0.00'], ['FV-2026-0002', '708.96', '0.00']], $this->unlettered($template, '411000', 'C0001'));
            self::assertSame([['MV-26-0004', '0.00', '780.70'], ['MV-26-0019', '0.00', '852.52']], $this->unlettered($template, '401000', 'F0001'));

            // February's VAT left to do: its return not prepared.
            self::assertSame(['2026-01-31'], array_map(static fn (VatReturn $return): string => $return->getPeriodEnd()->format('Y-m-d'), $this->entityManager->getRepository(VatReturn::class)->findBy(['dossier' => $template])));

            // The statements: the transfer of the 14/01 passes on the 16th (two days), the one of the 27/02 after the
            // dossier's date (left aside); January reconciled, February pointed before the 16th, its commission to enter.
            self::assertSame([
                ['BQ1 1', '01/01-31/01', '18500.00', '15038.87', true, [
                    ['15/01', 'CAISSE DE RETRAITE DU FOREZ (FICTIVE) · COTISATIONS DE DECEM', '-204.49', 'A'],
                    ['15/01', 'URSSAF LOIRE (SIMULEE) · COTISATIONS DE DECEMBRE 2025', '-952.04', 'A'],
                    ['15/01', 'PRELEVEMENT A LA SOURCE DE DECEMBRE 2025', '-57.73', 'A'],
                    ['16/01', 'CAFE DES ARTS (FICTIF) VIR-F25-0042', '480.00', 'A'],
                    ['28/01', 'SALAIRES NETS DE JANVIER 2026', '-2714.87', 'A'],
                    ['31/01', 'FRAIS DE TENUE DE COMPTE', '-12.00', 'A'],
                ]],
                ['BQ1 2', '01/02-28/02', '15038.87', '11113.47', false, [
                    ['15/02', 'CAISSE DE RETRAITE DU FOREZ (FICTIVE) · COTISATIONS DE JANVI', '-189.27', 'A'],
                    ['15/02', 'URSSAF LOIRE (SIMULEE) · COTISATIONS DE JANVIER 2026', '-953.47', 'A'],
                    ['15/02', 'PRELEVEMENT A LA SOURCE DE JANVIER 2026', '-57.73', 'A'],
                    ['26/02', 'COMMISSION D\'INTERVENTION', '-8.00', null],
                    ['28/02', 'FRAIS DE TENUE DE COMPTE', '-12.00', null],
                    ['28/02', 'SALAIRES NETS DE FEVRIER 2026', '-2704.93', null],
                ]],
            ], $this->statements($template));
        });
        self::assertSame('2026-02-28', $this->template($build)->getDossierDate()->format('Y-m-d'));

        // The report compares the ledger's month-end cash and provisional result, no longer the preview's.
        $signals = array_map(static fn (string $message): string => str_replace(["\u{202F}", "\u{00A0}"], ' ', $message), array_column($this->build($build)->getLastReport()['signals'] ?? [], 'message', 'code'));
        self::assertArrayNotHasKey('scenario.cash_provisional', $signals);
        self::assertStringContainsString('15 038,87 €, pour une cible de 12 000,00 €', $signals['scenario.cash_gap'] ?? '');
        // `mini` opens with a stock of flour and counts none at the end of February: its result is not compared on
        // purchases alone, the report says why (step 10.Q).
        self::assertArrayNotHasKey('scenario.result_gap', $signals);
        self::assertStringStartsWith('Le résultat provisoire n’est pas comparé au scénario : ', $signals['stock.variation_unknown'] ?? '');
        self::assertStringContainsString('aucun inventaire (`stock_count`) n’est déclaré en février 2026', $signals['stock.variation_unknown'] ?? '');
    }

    /**
     * The corporate tax (step 10.8b) on `mini` carried to May: N-1's tax computed on its taxable result (6 525, as
     * Vasseur's) is the reference of N's instalments, the first paid on 16/03 (the 15th is a Sunday); the 444000 of the
     * opening is N-1's balance, paid on 15/05; both in the bank of `settings.corporate_tax`. A statement a month.
     */
    public function testTheCorporateTaxFallsOnItsDays(): void
    {
        $frais = static fn (string $month, string $last): string => json_encode(['format' => 'peyra-dossier/1', 'chunk' => 'operations', 'period' => ['from' => $month.'-01', 'to' => $last],
            'operations' => [['kind' => 'bank', 'date' => $last, 'bank' => '512110', 'label' => 'Frais de tenue de compte', 'account' => '627000', 'amount' => '-12.00']]], \JSON_THROW_ON_ERROR);
        $paie = static fn (string $month, string $last): string => json_encode(['format' => 'peyra-dossier/1', 'chunk' => 'paie', 'period' => ['from' => $month.'-01', 'to' => $last],
            'months' => [['month' => $month, 'elements' => ['S001' => new \stdClass(), 'S002' => new \stdClass()]]]], \JSON_THROW_ON_ERROR);
        $build = $this->scenario('mini', [
            'societe' => static fn (array $company): array => ['dossier_date' => '2026-05-31'] + $company,
            'ouverture' => static function (array $opening): array {
                $opening['previous_exercise']['taxable_result'] = '43100.00';
                $opening['opening']['lines'][] = ['account' => '444000', 'label' => 'Impôt sur les sociétés 2025', 'credit' => '725.00'];

                return $opening;
            },
            'scenario' => static function (array $scenario): array {
                $scenario['end_state'] = ['unreconciled_from' => '2026-02-16'];

                return $scenario;
            },
        ]);
        foreach (['operations-2026-01', 'paie-2026-01', 'operations-2026-02', 'paie-2026-02'] as $chunk) {
            $this->add($build, $this->json('mini', $chunk));
        }
        foreach (['2026-03' => '2026-03-31', '2026-04' => '2026-04-30', '2026-05' => '2026-05-31'] as $month => $last) {
            $this->add($build, $frais($month, $last));
            $this->add($build, $paie($month, $last));
        }

        $template = $this->template($build);
        $this->within($template, function () use ($template): void {
            self::assertSame([['2026-03-16', 'BQ1'], [['444000', '1631.00', '0.00'], ['512110', '0.00', '1631.00']]], [[$this->entry($template, 'IS-2026-AC1')->getEntryDate()->format('Y-m-d'), $this->entry($template, 'IS-2026-AC1')->getJournal()->getCode()], self::lines($this->entry($template, 'IS-2026-AC1'))]);
            self::assertSame(['2026-05-15', [['444000', '725.00', '0.00'], ['512110', '0.00', '725.00']]], [$this->entry($template, 'IS-2025-SOLDE')->getEntryDate()->format('Y-m-d'), self::lines($this->entry($template, 'IS-2025-SOLDE'))]);
            self::assertSame([], $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template, 'document' => 'IS-2026-AC2']));
            // 444000: the opening's 725,00 paid, the first instalment ahead.
            self::assertSame('1631.00', (string) (self::balances($this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template]))['444000'] ?? Money::zero())->toDecimal());
            // January's statement reconciled, the others left (`unreconciled_from`, the line of February to enter).
            self::assertSame([true, false, false, false, false], array_map(static fn (array $statement): bool => $statement[4], $this->statements($template)));
        });
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: bool, 5: list<array{0: string, 1: string, 2: string, 3: ?string}>}>
     *                                                                                                                                          each statement: journal and number, period, opening, closing, validated, its lines (day, wording, amount, letter)
     */
    private function statements(Dossier $template): array
    {
        return array_map(static fn (BankStatement $statement): array => [
            $statement->getJournal()->getCode().' '.$statement->getNumber(),
            $statement->getStartsOn()->format('d/m').'-'.$statement->getEndsOn()->format('d/m'),
            (string) $statement->getOpeningBalance()->toDecimal(),
            (string) $statement->getClosingBalance()->toDecimal(),
            $statement->isReconciled(),
            array_map(static fn (BankStatementLine $line): array => [$line->getDate()->format('d/m'), $line->getLabel(), (string) $line->getAmount()->toDecimal(), $line->getLetter()], $statement->getLines()),
        ], $this->entityManager->getRepository(BankStatement::class)->findBy(['dossier' => $template], ['startsOn' => 'ASC', 'number' => 'ASC']));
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

    /**
     * A construction of the corpus with its chunks `societe`, `ouverture` and `scenario` installed, each changed first
     * when the test changes it.
     *
     * @param array<string, \Closure(array<array-key, mixed>): array<array-key, mixed>> $changes by chunk
     */
    private function scenario(string $corpus, array $changes = []): DossierBuild
    {
        $json = function (string $chunk) use ($corpus, $changes): string {
            $change = $changes[$chunk] ?? null;

            return null === $change ? $this->json($corpus, $chunk) : json_encode($change((array) json_decode($this->json($corpus, $chunk), true, flags: \JSON_THROW_ON_ERROR)), \JSON_THROW_ON_ERROR);
        };
        $build = $this->builds()->create($this->teacher, $json('societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        $this->add($build, $json('ouverture'));
        $this->add($build, $json('scenario'));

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
