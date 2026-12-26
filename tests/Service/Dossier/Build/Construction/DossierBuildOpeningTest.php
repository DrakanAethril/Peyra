<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Identity\User;
use App\Enum\Accounting\EntryOrigin;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Accounting\EntrySubscriptionRepository;
use App\Repository\Accounting\EntryTemplateRepository;
use App\Repository\Assets\FixedAssetRepository;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Repository\Inventory\StockMovementRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Repository\Payroll\MonthlyPayslipRepository;
use App\Repository\Payroll\PayrollMonthClosureRepository;
use App\Service\Dossier\Build\Construction\DossierBuildQueue;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\DossierContext;
use App\Service\Shared\Money;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Yaml\Yaml;

/**
 * The chunk `ouverture` added to a construction and installed through the doors (lot 10, step 10.6b): the payroll and
 * the payslips of December N-1 validated, the month closed and not posted, the fixed assets, the opening stock, the
 * subscriptions with their entry templates, and the entry of the à-nouveaux in the brouillard - derived accounts and
 * balancing line read from the validator's preview. Vasseur's is Vasseur's balance (459 260,31), the payroll's
 * difference apart; one chunk installs at a time; a refused chunk is not kept; a failure in the middle of the pass takes
 * the template back to the opening's step point.
 */
final class DossierBuildOpeningTest extends KernelTestCase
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

    public function testTheMiniCorpusInstallsItsOpening(): void
    {
        $build = $this->opened('mini');

        $chunks = $this->chunks($build);
        self::assertSame([DossierBuildChunkState::Installed, DossierBuildChunkState::Installed], [$chunks[0]->getState(), $chunks[1]->getState()], (string) $chunks[1]->getFailure());
        self::assertSame('Avant le morceau n° 2 (Ouverture)', $chunks[1]->getStepPoint()?->getName());
        $template = $this->template($build);
        $this->within($template, function () use ($template): void {
            self::assertCount(2, self::getContainer()->get(EmployeeRepository::class)->findByDossier($template));
            self::assertSame('2025-12', self::getContainer()->get(PayrollMonthClosureRepository::class)->findLast($template)?->getMonth()->format('Y-m'));
            self::assertCount(1, self::getContainer()->get(FixedAssetRepository::class)->findBy(['dossier' => $template]));
            self::assertCount(1, self::getContainer()->get(StockMovementRepository::class)->findBy(['dossier' => $template]));
            self::assertSame(2, self::getContainer()->get(MonthlyPayslipRepository::class)->count(['dossier' => $template]));
        });

        $lines = $this->opening($template);
        self::assertSame($this->total($lines, 'debit'), $this->total($lines, 'credit'));
        // The balancing of the preview (BuildValidatorTest): 10 700,74 to the credit of 110000.
        self::assertContains(['110000', '', '0.00', '10700.74'], $lines);
        self::assertContains(['411000', 'C0001', '480.00', '0.00'], $lines);
        self::assertContains(['310000', '', '185.00', '0.00'], $lines);
        self::assertContains(['120000', '', '0.00', '13600.00'], $lines);
    }

    /**
     * Vasseur's opening rewritten as a construction is AN-2026-001 of fixtures/demo/entries.yaml, 459 260,31 on each side:
     * the same balance account by account but for the social debts of December, which are the payroll engine's (the
     * complementary health, 437200, through the dossier's own rubrique 2010), their difference carried to 110000
     * (BuildVasseurJanuaryTest).
     */
    public function testVasseursOpeningIsVasseursBalance(): void
    {
        $build = $this->opened('vasseur-janvier');

        self::assertSame(DossierBuildChunkState::Installed, $this->chunks($build)[1]->getState(), (string) $this->chunks($build)[1]->getFailure());
        $template = $this->template($build);
        $lines = $this->opening($template);
        self::assertSame('459260.31', $this->total($lines, 'debit'));
        self::assertSame('459260.31', $this->total($lines, 'credit'));

        $ours = self::balances($lines);
        $vasseur = self::vasseur();
        $gaps = [];
        foreach (array_unique([...array_keys($ours), ...array_keys($vasseur)]) as $account) {
            $gap = ($ours[$account] ?? Money::zero())->minus($vasseur[$account] ?? Money::zero());
            if (!$gap->isZero()) {
                $gaps[] = $account.' '.$gap->toDecimal();
            }
        }
        sort($gaps);
        self::assertSame(['110000 -26.70', '431000 20.89', '437100 -0.02', '442100 5.83'], $gaps);

        $this->within($template, function () use ($template): void {
            self::assertCount(10, self::getContainer()->get(EmployeeRepository::class)->findByDossier($template));
            self::assertSame(10, self::getContainer()->get(MonthlyPayslipRepository::class)->count(['dossier' => $template]));
            self::assertCount(37, self::getContainer()->get(StockMovementRepository::class)->findBy(['dossier' => $template]));
            self::assertCount(2, self::getContainer()->get(EntrySubscriptionRepository::class)->findBy(['dossier' => $template]));
            self::assertNotNull(self::getContainer()->get(EntryTemplateRepository::class)->findOneBy(['dossier' => $template, 'code' => 'ABO1']));
        });
    }

    public function testOneChunkInstallsAtATime(): void
    {
        $build = $this->created('mini');

        try {
            $this->builds()->add($this->teacher, $build, $this->json('mini', 'ouverture'), 12, new \DateTimeImmutable(self::AT));
            self::fail('Le morceau n° 1 s’installe encore.');
        } catch (DossierBuildRefused $busy) {
            self::assertSame(DossierBuilds::BUSY_SECONDS, $busy->retryAfterSeconds);
            self::assertStringContainsString('Le morceau n° 1 (Société) est en cours d’installation', $busy->getMessage());
        }
        self::assertCount(1, $this->chunks($build));

        $this->advance($build);
        // Another one being received at this very moment (step 15.2): both would take the rank 2.
        $receiving = self::getContainer()->get(LockFactory::class)->createLock(DossierBuilds::receivingLock((int) $build->getId()));
        self::assertTrue($receiving->acquire());
        try {
            $this->builds()->add($this->teacher, $this->build($build), $this->json('mini', 'ouverture'), 12, new \DateTimeImmutable(self::AT));
            self::fail('Un autre morceau est en cours de réception.');
        } catch (DossierBuildRefused $busy) {
            self::assertSame(DossierBuilds::BUSY_SECONDS, $busy->retryAfterSeconds);
            self::assertStringContainsString('en cours de réception', $busy->getMessage());
        } finally {
            $receiving->release();
        }
        self::assertCount(1, $this->chunks($build));
        $chunk = $this->builds()->add($this->teacher, $this->build($build), $this->json('mini', 'ouverture'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk);
        self::assertSame(2, $chunk->getRank());
        self::assertSame(DossierBuildChunkState::Installing, $chunk->getState());
    }

    public function testARefusedChunkIsNotKept(): void
    {
        $build = $this->created('mini');
        $this->advance($build);
        self::getContainer()->get(DossierBuildQueue::class)->take();
        $document = json_decode($this->json('mini', 'ouverture'), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($document) && \is_array($document['opening']));
        $document['opening']['balancing_account'] = '101300';

        $refusal = $this->builds()->add($this->teacher, $this->build($build), $document, 12, new \DateTimeImmutable(self::AT));

        self::assertInstanceOf(BuildRefusal::class, $refusal);
        self::assertSame('accounting.balancing_account', $refusal->code->value);
        self::assertCount(1, $this->chunks($build));
        self::assertSame([], self::getContainer()->get(DossierBuildQueue::class)->take());
    }

    public function testAFailureInTheMiddleOfTheOpeningReturnsToItsStepPoint(): void
    {
        $build = $this->created('mini');
        $this->advance($build);
        $this->builds()->add($this->teacher, $this->build($build), $this->json('mini', 'ouverture'), 12, new \DateTimeImmutable(self::AT));
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        self::assertTrue($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)), 'La première passe pose le point d’étape.');
        // After the point, January closes: payroll, fixed asset and stock go in, then the à-nouveaux are refused.
        $template = $this->template($build);
        $this->within($template, function () use ($template): void {
            self::getContainer()->get(PeriodRepository::class)->findAt($template, new \DateTimeImmutable('2026-01-01'))?->close();
            $this->entityManager->flush();
        });

        self::assertFalse($runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)));

        $chunks = $this->chunks($build);
        self::assertSame([DossierBuildChunkState::Installed, DossierBuildChunkState::Failed], [$chunks[0]->getState(), $chunks[1]->getState()]);
        self::assertStringStartsWith('La balance d’ouverture n’a pas pu être installé', (string) $chunks[1]->getFailure());
        $template = $this->template($build);
        $this->within($template, function () use ($template): void {
            self::assertSame([], self::getContainer()->get(EmployeeRepository::class)->findByDossier($template), 'La paie installée avant l’échec est repartie avec le retour.');
            self::assertSame([], self::getContainer()->get(FixedAssetRepository::class)->findBy(['dossier' => $template]));
            self::assertFalse(self::getContainer()->get(PeriodRepository::class)->findAt($template, new \DateTimeImmutable('2026-01-01'))?->isClosed());
        });
        self::assertSame([], $this->opening($template));
        self::assertSame('Banque Lumen (fictive)', $this->within($template, fn (): ?string => self::getContainer()->get(\App\Repository\Accounting\AccountRepository::class)->findOneByNumber($template, '512110')?->getLabel()), 'Le morceau société reste installé.');
    }

    /** A construction of the corpus with its chunks `societe` and `ouverture` installed. */
    private function opened(string $corpus): DossierBuild
    {
        $build = $this->created($corpus);
        $this->advance($build);
        $chunk = $this->builds()->add($this->teacher, $this->build($build), $this->json($corpus, 'ouverture'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->message : '');
        $this->advance($build);

        return $build;
    }

    private function created(string $corpus): DossierBuild
    {
        $build = $this->builds()->create($this->teacher, $this->json($corpus, 'societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');

        return $build;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 10 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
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

    /** @return list<array{0: string, 1: string, 2: string, 3: string}> the entry of the à-nouveaux: account, third party, debit, credit */
    private function opening(Dossier $template): array
    {
        return $this->within($template, function () use ($template): array {
            $entries = $this->entityManager->getRepository(Entry::class)->findBy(['dossier' => $template, 'origin' => EntryOrigin::Opening]);
            $lines = [];
            foreach ($entries as $entry) {
                self::assertFalse($entry->isValidated(), 'Au brouillard : validée à l’assemblage de son mois.');
                foreach ($entry->getLines() as $line) {
                    $lines[] = [$line->getAccount()->getNumber(), $line->getThirdParty()?->getCode() ?? '', (string) $line->getDebit()->toDecimal(), (string) $line->getCredit()->toDecimal()];
                }
            }

            return $lines;
        });
    }

    /** @param list<array{0: string, 1: string, 2: string, 3: string}> $lines */
    private function total(array $lines, string $side): string
    {
        $total = Money::zero();
        foreach ($lines as $line) {
            $total = $total->plus(Money::euros('debit' === $side ? $line[2] : $line[3]));
        }

        return (string) $total->toDecimal();
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $lines
     *
     * @return array<string, Money> by account, debit positive
     */
    private static function balances(array $lines): array
    {
        $balances = [];
        foreach ($lines as [$account, , $debit, $credit]) {
            $balances[$account] = ($balances[$account] ?? Money::zero())->plus(Money::euros($debit))->minus(Money::euros($credit));
        }

        return $balances;
    }

    /** @return array<string, Money> AN-2026-001 of the demonstration, by account, debit positive */
    private static function vasseur(): array
    {
        $file = Yaml::parseFile(\dirname(__DIR__, 5).'/fixtures/demo/entries.yaml');
        \assert(\is_array($file) && \is_array($file['entries']));
        $balances = [];
        foreach ($file['entries'] as $entry) {
            \assert(\is_array($entry) && \is_array($entry['lines']));
            if ('AN-2026-001' !== $entry['document']) {
                continue;
            }
            foreach ($entry['lines'] as $line) {
                \assert(\is_array($line));
                $account = $line['account'] ?? null;
                $debit = $line['debit'] ?? '0';
                $credit = $line['credit'] ?? '0';
                \assert(\is_scalar($account) && \is_scalar($debit) && \is_scalar($credit));
                $account = (string) $account;
                $balances[$account] = ($balances[$account] ?? Money::zero())->plus(Money::euros((string) $debit))->minus(Money::euros((string) $credit));
            }
        }

        return $balances;
    }
}
