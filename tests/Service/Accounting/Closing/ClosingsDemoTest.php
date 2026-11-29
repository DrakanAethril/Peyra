<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting\Closing;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\Exercise;
use App\Entity\Dossier\RestorePoint;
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
use App\Repository\Dossier\ExerciseRepository;
use App\Repository\Dossier\PeriodRepository;
use App\Service\Accounting\Closing\ClosingReadings;
use App\Service\Accounting\Closing\Closings;
use App\Service\Accounting\Ledger\EntryDraft;
use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRefused;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\Ledger;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Accounting\Lettering\Lettering;
use App\Service\Closing\Inventory\InventoryWorks;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\DossierDates;
use App\Service\Dossier\Restore\Restorations;
use App\Service\Dossier\Restore\RestorePoints;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Assistance\Assistance;
use App\Service\Shared\Money;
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

    /**
     * Review 3.9: the date carried to 05/01/2027 opens 2027 before 2026 is closed; a December invoice is
     * paid in January and lettered with its payment. Closing 2026 then adds its à-nouveaux to 2027 and
     * rewrites nothing: 2027 opens on what 2026 closed on, the payment counted once, the lettering whole,
     * 2026 refusing its entries, a copy of the dossier whole.
     */
    public function testJanuaryIsEnteredBefore2026Closes(): void
    {
        $context = self::getContainer()->get(DossierContext::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $context->within($this->dossier, function () use ($entityManager): void {
            $ledger = self::getContainer()->get(Ledger::class);
            $amount = Money::cents(144_000);
            $invoice = $ledger->draft($this->dossier, new EntryDraft('ACH', new \DateTimeImmutable('2026-12-15'), 'FA-REV-39', 'Facture de décembre', [
                EntryLineDraft::debit('607000', Money::cents(120_000)),
                EntryLineDraft::debit('445660', Money::cents(24_000)),
                EntryLineDraft::credit('401000', $amount, 'Facture de décembre', 'F0001', new \DateTimeImmutable('2027-01-15')),
            ]), 'test');
            $ledger->validate([$invoice], 'test');

            self::assertNotNull(self::getContainer()->get(DossierDates::class)->move($this->dossier, new \DateTimeImmutable('2027-01-05'), $this->teacher, new \DateTimeImmutable('2026-11-29 08:05')));
            $entityManager->flush();
            $next = self::getContainer()->get(ExerciseRepository::class)->findAt($this->dossier, new \DateTimeImmutable('2027-01-05')) ?? throw new \LogicException('The date opened 2027.');
            self::assertSame(['2027', '2027-01-01', '2027-12-31', false], [$next->getCode(), $next->getStartsOn()->format('Y-m-d'), $next->getEndsOn()->format('Y-m-d'), $next->isClosed()]);

            $payment = $ledger->draft($this->dossier, new EntryDraft('BQ1', new \DateTimeImmutable('2027-01-05'), 'VIR-REV-39', 'Règlement de la facture de décembre', [
                EntryLineDraft::debit('401000', $amount, 'Règlement FA-REV-39', 'F0001'),
                EntryLineDraft::credit('512100', $amount, 'Règlement FA-REV-39'),
            ]), 'test');
            $ledger->validate([$payment], 'test');
            $invoiceLine = $invoice->getLines()[2];
            $letter = self::getContainer()->get(Lettering::class)->letter($this->dossier, [(int) $invoiceLine->getId(), (int) $payment->getLines()[0]->getId()], 'test')->letter;
            // Before the closing, the open items of a third party read across both exercises: nothing owed to F0001 on that invoice.
            $reader = self::getContainer()->get(LedgerReader::class);
            self::assertSame('2026-01-01', $reader->openItemsStart($this->dossier, new \DateTimeImmutable('2027-01-05'))?->format('Y-m-d'));

            $closing = $this->balances('2026-01-01', '2026-12-31', EntryScope::WithDrafts);
            $result = 0;
            foreach ($closing as $number => $balance) {
                if (\in_array(((string) $number)[0], ['6', '7'], true)) {
                    $result -= $balance;
                }
            }
            $exercise = self::getContainer()->get(ExerciseRepository::class)->findAt($this->dossier, new \DateTimeImmutable('2026-12-31')) ?? throw new \LogicException('2026');
            $outcome = self::getContainer()->get(Closings::class)->closeExercise($this->dossier, $exercise, $this->teacher, Assistance::at(AssistanceLevel::Warnings), new \DateTimeImmutable('2026-11-29 08:10'));

            self::assertSame(['2027', false], [$outcome->next->getCode(), $outcome->nextOpened]);
            self::assertSame($next->getId(), $outcome->next->getId());
            $opening = $outcome->opening ?? throw new \LogicException('The à-nouveaux are written.');
            self::assertSame(['AN-2027-00001', '2027-01-01'], [$opening->getNumberLabel(), $opening->getEntryDate()->format('Y-m-d')]);

            // The opening balance sheet of 2027 is the closing one of 2026, account by account.
            $expected = [];
            foreach ($closing as $number => $balance) {
                $class = ((string) $number)[0];
                if ($class >= '1' && $class <= '5' && 0 !== $balance) {
                    $expected[$number] = $balance;
                }
            }
            $expected['120000'] = ($expected['120000'] ?? 0) - $result;
            ksort($expected);
            self::assertSame($expected, array_filter($this->balances('2027-01-01', '2027-01-01', EntryScope::Validated)));

            // January's payment is still there, once: 2027 at its end is the opening plus the payment.
            self::assertSame(EntryState::Validated, $payment->getState());
            $january = array_filter($this->balances('2027-01-01', '2027-01-31', EntryScope::Validated));
            self::assertSame($expected['512100'] - 144_000, $january['512100']);
            self::assertSame(($expected['401000'] ?? 0) + 144_000, $january['401000'] ?? 0);

            // The invoice is carried with its letter: its group is whole in 2027, the payment's partner.
            $carried = array_values(array_filter($opening->getLines(), static fn ($line): bool => 'F0001' === $line->getThirdParty()?->getCode() && str_contains($line->getLabel(), 'FA-REV-39')));
            self::assertCount(1, $carried);
            self::assertSame([$letter, 144_000], [$carried[0]->getLetter(), $carried[0]->getCredit()->cents]);
            $group = array_filter(
                self::getContainer()->get(EntryLineRepository::class)->findOnAccount($invoiceLine->getAccount(), $invoiceLine->getThirdParty(), true),
                static fn ($line): bool => $letter === $line->getLetter(),
            );
            self::assertCount(2, $group);
            self::assertSame(0, array_sum(array_map(static fn ($line): int => $line->getDebit()->cents - $line->getCredit()->cents, $group)));
            self::assertSame(['2027'], array_values(array_unique(array_map(static fn ($line): string => $line->getEntry()->getExercise()->getCode(), $group))));

            // 2026 is closed: it takes no entry any more.
            try {
                $ledger->draft($this->dossier, new EntryDraft('OD', new \DateTimeImmutable('2026-12-20'), 'OD-REV-39', 'Après la clôture', [
                    EntryLineDraft::debit('607000', Money::cents(1_000)),
                    EntryLineDraft::credit('512100', Money::cents(1_000)),
                ]), 'test');
                self::fail('A closed exercise takes no entry.');
            } catch (EntryRefused $refused) {
                self::assertStringContainsString('L’exercice 2026 est clos', implode(' ', $refused->errors));
            }
        });

        $points = self::getContainer()->get(RestorePoints::class);
        $point = $points->create($this->dossier, 'Après clôture', RestorePointOrigin::Manual, $this->teacher, new \DateTimeImmutable('2026-11-29 08:20'));
        $entityManager->flush();
        self::assertTrue(self::getContainer()->get(RestoreRunner::class)->preparePoint((int) $point->getId(), new \DateTimeImmutable('2026-11-29 08:21')));
        $export = new CanonicalDossierExport(self::getContainer()->get(Connection::class), self::getContainer()->get(CopyPlan::class), self::getContainer()->get(DossierCopier::class));
        self::assertSame($export->of($this->dossier), $export->of($point->getSnapshot()));
    }

    /** The date opens the exercise that follows the last one, and only that one. */
    public function testTheDateOpensTheFollowingExerciseOnly(): void
    {
        $dates = self::getContainer()->get(DossierDates::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $codes = fn (): array => self::getContainer()->get(DossierContext::class)->within($this->dossier, fn (): array => array_map(static fn (Exercise $exercise): string => $exercise->getCode(), self::getContainer()->get(ExerciseRepository::class)->findByDossier($this->dossier)));

        $dates->move($this->dossier, new \DateTimeImmutable('2028-02-01'), $this->teacher, new \DateTimeImmutable('2026-11-29 08:05'));
        $entityManager->flush();
        self::assertSame(['2026', '2025'], $codes());

        // A point posed before 2027 existed: going back to it keeps the date, so 2027 opens again, empty.
        $point = self::getContainer()->get(RestorePoints::class)->create($this->dossier, 'Avant janvier', RestorePointOrigin::Manual, $this->teacher, new \DateTimeImmutable('2026-11-29 08:05'));
        $entityManager->flush();
        self::assertTrue(self::getContainer()->get(RestoreRunner::class)->preparePoint((int) $point->getId(), new \DateTimeImmutable('2026-11-29 08:05')));

        $dates->move($this->dossier, new \DateTimeImmutable('2027-12-31'), $this->teacher, new \DateTimeImmutable('2026-11-29 08:06'));
        $dates->move($this->dossier, new \DateTimeImmutable('2027-03-01'), $this->teacher, new \DateTimeImmutable('2026-11-29 08:07'));
        $entityManager->flush();
        self::assertSame(['2027', '2026', '2025'], $codes());
        $opened = $this->exerciseId('2027-03-01');
        // January 2027 waits for 2026's closing: its à-nouveaux are dated 01/01/2027.
        self::getContainer()->get(DossierContext::class)->within($this->dossier, function (): void {
            $january = self::getContainer()->get(PeriodRepository::class)->findAt($this->dossier, new \DateTimeImmutable('2027-01-15')) ?? throw new \LogicException('January 2027.');
            self::assertContains('L’exercice 2026 n’est pas clos : ses à-nouveaux entreront dans celui-ci, dont les périodes se closent après lui.', self::getContainer()->get(ClosingReadings::class)->periodFacts($this->dossier, $january)->refusals);
        });

        $point = $entityManager->find(RestorePoint::class, $point->getId()) ?? throw new \LogicException('The point.');
        $return = self::getContainer()->get(Restorations::class)->returnTo($point, false, $this->teacher, new \DateTimeImmutable('2026-11-29 08:08'));
        self::assertTrue(self::getContainer()->get(RestoreRunner::class)->restore((int) $return->getId(), new \DateTimeImmutable('2026-11-29 08:09')));
        $entityManager->clear();
        $this->dossier = $entityManager->find(Dossier::class, $this->dossier->getId()) ?? throw new \LogicException('The dossier.');
        self::assertSame(['2027', '2026', '2025'], $codes());
        self::assertNotSame($opened, $this->exerciseId('2027-03-01'), '2027 est rouvert après le retour au point.');
    }

    private function exerciseId(string $day): ?int
    {
        return self::getContainer()->get(DossierContext::class)->within($this->dossier, fn (): ?int => self::getContainer()->get(ExerciseRepository::class)->findAt($this->dossier, new \DateTimeImmutable($day))?->getId());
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
