<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting\Closing;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Enum\Accounting\AssistanceLevel;
use App\Enum\Accounting\EntryState;
use App\Enum\Closing\InventoryWorkKind;
use App\Enum\Dossier\RestorePointOrigin;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Accounting\AccountRepository;
use App\Repository\Accounting\EntryLineRepository;
use App\Repository\Accounting\EntryRepository;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Tests\Support\CanonicalDossierExport;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The demonstration's exercise 2026 closed (step 3.8), its inventory's accruals and accrued interest
 * passed, on 05/01/2027: the opening balance sheet of 2027 is the closing one of 2026 account by account,
 * the result carried to 120000, the reversals of the inventory passed to the brouillard on 01/01/2027,
 * the lettering and the payments of 2027 reading the à-nouveaux only, and a copy of the closed dossier
 * whole.
 */
final class ClosingsDemoTest extends KernelTestCase
{
    private Dossier $dossier;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-29 08:00'));
        $installer = self::getContainer()->get(DemoInstaller::class);
        $installer->installTemplate('test', new \DateTimeImmutable('2026-11-29 08:00'));
        $this->dossier = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');
        $this->teacher = new User('uid:cloture', 'prof.cloture', 'Prof Clôture', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], new \DateTimeImmutable('2026-11-29 08:00'));
        self::getContainer()->get(EntityManagerInterface::class)->persist($this->teacher);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /** Closed on its last day, 2026 leaves its reversals to Travaux d'inventaire until 01/01/2027, and says so (review 3.9). */
    public function testClosedOnItsLastDayTheReversalsWait(): void
    {
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            $works = self::getContainer()->get(InventoryWorks::class);
            $this->dossier->moveDate(new \DateTimeImmutable('2026-12-31'), new \DateTimeImmutable('2026-11-29 08:05'));
            $exercise = $works->exercise($this->dossier) ?? throw new \LogicException('2026');
            self::assertTrue($works->post($this->dossier, $exercise, InventoryWorkKind::Accruals, 'test')->posted);
            self::getContainer()->get(EntityManagerInterface::class)->flush();

            $outcome = self::getContainer()->get(Closings::class)->closeExercise($this->dossier, $exercise, $this->teacher, Assistance::at(AssistanceLevel::Warnings), new \DateTimeImmutable('2026-11-29 08:10'));

            self::assertSame(['2027', false], [$outcome->next->getCode(), $outcome->reversalsPosted]);
            self::assertSame([], $works->standing($this->dossier, 'EXT-2027'));
        });
    }

    public function testTheOpeningOf2027IsTheClosingOf2026(): void
    {
        $context = self::getContainer()->get(DossierContext::class);
        $context->within($this->dossier, function (): void {
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $works = self::getContainer()->get(InventoryWorks::class);
            $this->dossier->moveDate(new \DateTimeImmutable('2027-01-05'), new \DateTimeImmutable('2026-11-29 08:05'));
            $exercise = $works->exercise($this->dossier) ?? throw new \LogicException('2026');
            foreach ([InventoryWorkKind::Accruals, InventoryWorkKind::Loans] as $kind) {
                self::assertTrue($works->post($this->dossier, $exercise, $kind, 'test')->posted);
                $entityManager->flush();
            }
            $toReverse = [];
            foreach (['INV-REG-2026', 'INV-EMP-2026'] as $document) {
                foreach ($works->standing($this->dossier, $document) as $entry) {
                    foreach ($entry->getLines() as $line) {
                        $toReverse[] = [$line->getAccount()->getNumber(), $line->getCredit()->cents, $line->getDebit()->cents];
                    }
                }
            }
            $closing = $this->balances('2026-01-01', '2026-12-31', EntryScope::WithDrafts);
            $result = 0;
            foreach ($closing as $number => $balance) {
                // Account numbers are array keys: PHP makes them integers.
                if (\in_array(((string) $number)[0], ['6', '7'], true)) {
                    $result -= $balance;
                }
            }

            $outcome = self::getContainer()->get(Closings::class)->closeExercise($this->dossier, $exercise, $this->teacher, Assistance::at(AssistanceLevel::Warnings), new \DateTimeImmutable('2026-11-29 08:10'));

            self::assertSame(['2027', true, true], [$outcome->next->getCode(), $outcome->nextOpened, $outcome->reversalsPosted]);
            self::assertSame(RestorePointOrigin::BeforeClosing, $outcome->point->getOrigin());
            $opening = $outcome->opening ?? throw new \LogicException('The à-nouveaux are written.');
            self::assertSame([EntryState::Validated, 'AN-2027-00001', 'AN-2027'], [$opening->getState(), $opening->getNumberLabel(), $opening->getDocument()]);
            self::assertSame(0, self::getContainer()->get(EntryRepository::class)->countDraftsInExercise($exercise), 'Le brouillard de 2026 est validé.');

            // Account by account, 2027 opens on what 2026 closed on; the result joins 120000.
            $opened = $this->balances('2027-01-01', '2027-01-01', EntryScope::Validated);
            $expected = [];
            foreach ($closing as $number => $balance) {
                $class = ((string) $number)[0];
                if ($class >= '1' && $class <= '5' && 0 !== $balance) {
                    $expected[$number] = $balance;
                }
            }
            $expected['120000'] = ($expected['120000'] ?? 0) - $result;
            ksort($expected);
            self::assertGreaterThan(0, $result, 'Vasseur gagne de l’argent en 2026.');
            self::assertSame($expected, array_filter($opened));

            // The reversals of the inventory, on 01/01/2027, mirror what 2026 accrued.
            $reversals = $works->standing($this->dossier, 'EXT-2027');
            self::assertCount(1, $reversals);
            self::assertSame([EntryState::Draft, '2027-01-01'], [$reversals[0]->getState(), $reversals[0]->getEntryDate()->format('Y-m-d')]);
            $mirror = array_map(static fn ($line): array => [$line->getAccount()->getNumber(), $line->getDebit()->cents, $line->getCredit()->cents], $reversals[0]->getLines());
            sort($mirror);
            sort($toReverse);
            self::assertSame($toReverse, $mirror);

            // The lettering and the payments of 2027 read its à-nouveaux, never the lines of 2026.
            $lettrable = self::getContainer()->get(EntryLineRepository::class)->findValidatedOnLettrableAccounts();
            self::assertNotEmpty($lettrable);
            self::assertSame(['2027'], array_values(array_unique(array_map(static fn ($line): string => $line->getEntry()->getExercise()->getCode(), $lettrable))));
        });

        // A copy of the closed dossier is the dossier.
        $points = self::getContainer()->get(RestorePoints::class);
        $point = $points->create($this->dossier, 'Après clôture', RestorePointOrigin::Manual, $this->teacher, new \DateTimeImmutable('2026-11-29 08:20'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertTrue(self::getContainer()->get(RestoreRunner::class)->preparePoint((int) $point->getId(), new \DateTimeImmutable('2026-11-29 08:21')));
        $export = new CanonicalDossierExport(self::getContainer()->get(Connection::class), self::getContainer()->get(CopyPlan::class), self::getContainer()->get(DossierCopier::class));
        self::assertSame($export->of($this->dossier), $export->of($point->getSnapshot()));
    }

    /** @return array<int|string, int> balance in cents by account number, over a window */
    private function balances(string $from, string $to, EntryScope $scope): array
    {
        $numbers = [];
        foreach (self::getContainer()->get(AccountRepository::class)->findPlan($this->dossier) as $account) {
            $numbers[(int) $account->getId()] = $account->getNumber();
        }
        $balances = [];
        foreach (self::getContainer()->get(LedgerReader::class)->accountTotals($this->dossier, new \DateTimeImmutable($from), new \DateTimeImmutable($to), $scope) as $id => $totals) {
            $balances[$numbers[$id]] = $totals->balance()->cents;
        }
        ksort($balances);

        return $balances;
    }
}
