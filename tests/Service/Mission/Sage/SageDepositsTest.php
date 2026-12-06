<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Entity\Accounting\Entry;
use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\Dossier;
use App\Entity\Mission\SageDeposit;
use App\Entity\ThirdParty\ThirdParty;
use App\Enum\Accounting\EntryState;
use App\Enum\Dossier\DossierKind;
use App\Enum\Mission\SageDepositState;
use App\Enum\Mission\SageSetAsideReason;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\Distribution\Distributions;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\Sage\SageDepositRunner;
use App\Service\Mission\Sage\SageDeposits;
use App\Service\Mission\Sage\SageFecRefusal;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The Sage deposits on the demonstration (lot 8, step 8.3): « Avril sur Sage » given to a
 * distribution of Menuiserie Vasseur to two students; the right export of Sage 100 deposited for
 * one, the export with typical errors for the other (tests/Fixtures/Sage/LISEZ-MOI.md). Each deposit
 * becomes a read-only dossier - the copy copied, the entries the student added written validated -,
 * the copy stays as it was, a later deposit replaces the earlier, a pass that fails says why, a
 * distribution withdrawn takes its deposits with it.
 */
final class SageDepositsTest extends KernelTestCase
{
    use GivesAMissionOnSage;

    private EntityManagerInterface $entityManager;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->now = new \DateTimeImmutable('2026-12-06 10:00');
    }

    public function testEachExportBecomesAReadOnlyDepositAndTheCopyStaysAsItWas(): void
    {
        [$assignment, $lea, $hugo, $leaCopy, $hugoCopy] = $this->givenOnSage();
        $deposits = self::getContainer()->get(SageDeposits::class);
        $before = $this->validatedEntries($leaCopy);

        $right = $deposits->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-juste.txt'), 'vasseur-avril.txt', $lea, $this->now);
        self::assertInstanceOf(SageDeposit::class, $right);
        self::assertSame(SageDepositState::Pending, $right->getState());
        self::assertSame(hash('sha256', self::fixture('sage100-vasseur-avril-juste.txt')), $right->getSha256());
        self::assertFalse($right->isLate());
        self::assertTrue(self::getContainer()->get(SageDepositRunner::class)->make((int) $right->getId(), $this->now));

        $right = $this->reload($right);
        self::assertSame(SageDepositState::Ready, $right->getState());
        $made = $right->getDossier();
        self::assertNotNull($made);
        self::assertSame(DossierKind::SageDeposit, $made->getKind());
        self::assertSame($leaCopy->getDossierDate()->format('Y-m-d'), $made->getDossierDate()->format('Y-m-d'));
        $report = $right->getReport();
        self::assertSame([5, 239, []], [$report['written'], $report['present'], $report['setAside']]);
        // The copy's reprise of 2025 (a closed exercise) is not missing from an export of 2026.
        self::assertSame(0, $report['absent']);
        self::assertSame(['accounts' => [], 'thirdParties' => [], 'journals' => []], $report['created']);
        self::assertSame(['tabulation', 'Windows-1252', false], [$report['separator'], $report['encoding'], $report['regrouped']]);

        // The copy's validated entries, then the five purchases of April, validated and numbered after March's.
        $written = $this->validatedEntries($made);
        self::assertCount(\count($before) + 5, $written);
        $april = array_values(array_filter($written, static fn (Entry $entry): bool => $entry->getEntryDate()->format('Y-m') >= '2026-04'));
        self::assertSame(['F26-0118', 'FT-2604-31022', 'FM-2026-0158', 'FA-2604-0131', 'DEL-2026-0016'], array_map(static fn (Entry $entry): string => $entry->getDocument(), $april));
        foreach ($april as $entry) {
            self::assertNotNull($entry->getNumber());
        }
        self::assertCount(\count($before), $this->validatedEntries($leaCopy), 'the student’s copy is not touched');

        // The mission is handed in by the deposit.
        $progress = self::getContainer()->get(MissionProgressRepository::class)->findOneFor($assignment, $leaCopy);
        self::assertNotNull($progress);
        self::assertTrue($progress->isSubmitted());
        self::assertNull($progress->getRestorePoint());

        // The export with typical errors: the unbalanced entry set aside, the student's sawmill created in the deposit alone.
        [$assignment, $hugo, $hugoCopy] = [$this->fresh($assignment), $this->fresh($hugo), $this->fresh($hugoCopy)];
        $errors = $deposits->receive($assignment, $hugoCopy, self::fixture('sage100-vasseur-avril-erreurs.txt'), 'hugo.txt', $hugo, $this->now);
        self::assertInstanceOf(SageDeposit::class, $errors);
        self::assertTrue(self::getContainer()->get(SageDepositRunner::class)->make((int) $errors->getId(), $this->now));
        $errors = $this->reload($errors);
        $report = $errors->getReport();
        self::assertSame(5, $report['written']);
        self::assertSame([['DEL-2026-0016', SageSetAsideReason::Unbalanced->value, 'L’écriture n’est pas équilibrée : écart de 80,00 au crédit.']], array_map(static fn (array $aside): array => [$aside['piece'], $aside['reason'], $aside['message']], $report['setAside']));
        self::assertSame([['code' => 'F0022', 'name' => 'Scierie Haut Forez']], $report['created']['thirdParties']);
        self::assertSame([], $report['created']['accounts'], '60700000 finds 607000 by its root (DECISIONS 8.2)');
        self::assertNotNull($this->thirdParty($errors->getDossier() ?? throw new \LogicException(), 'F0022'));
        self::assertNull($this->thirdParty($hugoCopy, 'F0022'));
        self::assertNull($this->thirdParty($leaCopy, 'F0022'));
    }

    public function testALaterDepositReplacesTheEarlierAndARefusedFileWritesNothing(): void
    {
        [$assignment, $lea, , $leaCopy] = $this->givenOnSage();
        $deposits = self::getContainer()->get(SageDeposits::class);
        $runner = self::getContainer()->get(SageDepositRunner::class);

        $refused = $deposits->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-exercice-2025.txt'), '2025.txt', $lea, $this->now);
        self::assertInstanceOf(SageFecRefusal::class, $refused);
        self::assertStringStartsWith('Les écritures de ce fichier vont du 01/01/2025', $refused->message);
        self::assertSame(0, $this->rows(SageDeposit::class));

        $first = $deposits->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-juste.txt'), 'premier.txt', $lea, $this->now);
        self::assertInstanceOf(SageDeposit::class, $first);
        $runner->make((int) $first->getId(), $this->now);
        $firstDossier = (int) $this->reload($first)->getDossier()?->getId();

        [$assignment, $lea, $leaCopy] = [$this->fresh($assignment), $this->fresh($lea), $this->fresh($leaCopy)];
        $second = $deposits->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-erreurs.txt'), 'second.txt', $lea, $this->now->modify('+1 hour'));
        self::assertInstanceOf(SageDeposit::class, $second);
        self::assertTrue($runner->make((int) $second->getId(), $this->now));

        $first = $this->reload($first);
        self::assertSame([SageDepositState::Replaced, null], [$first->getState(), $first->getDossier()]);
        self::assertSame('premier.txt', $first->getFileName(), 'a replaced deposit stays as a line of history, with its file');
        self::assertNull($this->entityManager->find(Dossier::class, $firstDossier), 'its dossier is deleted');
        self::assertSame(SageDepositState::Ready, $this->reload($second)->getState());
    }

    public function testAPassThatFailsSaysWhyAndIsMadeOnceRelaunched(): void
    {
        [$assignment, $lea, , $leaCopy] = $this->givenOnSage();
        $deposits = self::getContainer()->get(SageDeposits::class);
        $runner = self::getContainer()->get(SageDepositRunner::class);
        $connection = self::getContainer()->get(Connection::class);

        $deposit = $deposits->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-juste.txt'), 'avril.txt', $lea, $this->now);
        self::assertInstanceOf(SageDeposit::class, $deposit);
        // The copy's exercise closed between the deposit and its making: the plan refuses it then.
        $connection->executeStatement('UPDATE exercise SET closed = 1 WHERE dossier_id = ?', [$leaCopy->getId()]);
        self::assertFalse($runner->make((int) $deposit->getId(), $this->now));
        $deposit = $this->reload($deposit);
        self::assertSame(SageDepositState::Failed, $deposit->getState());
        self::assertStringStartsWith('Les écritures de ce fichier vont du', (string) $deposit->getFailure());
        self::assertNull($deposit->getDossier());
        self::assertSame(0, $this->rows(Dossier::class, DossierKind::SageDeposit), 'no deposit dossier left behind');

        $connection->executeStatement('UPDATE exercise SET closed = 0 WHERE dossier_id = ? AND code = ?', [$leaCopy->getId(), '2026']);
        $deposit->requeue();
        $this->entityManager->flush();
        self::assertTrue($runner->make((int) $deposit->getId(), $this->now));
        self::assertSame(SageDepositState::Ready, $this->reload($deposit)->getState());
    }

    public function testADepositAStoppedWorkerLeftIsMadeByTheScheduledTask(): void
    {
        [$assignment, $lea, , $leaCopy] = $this->givenOnSage();
        $deposit = self::getContainer()->get(SageDeposits::class)->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-juste.txt'), 'avril.txt', $lea, $this->now);
        self::assertInstanceOf(SageDeposit::class, $deposit);
        // The worker stopped in the middle of the pass: the deposit says « en fabrication », its transaction never committed.
        $deposit->making();
        $this->entityManager->flush();

        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException())->find('app:sage-deposits:advance'));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 dépôt(s) Sage traité(s).', $tester->getDisplay());
        $deposit = $this->reload($deposit);
        self::assertSame(SageDepositState::Ready, $deposit->getState());
        self::assertNotNull($deposit->getDossier());
        self::assertSame(1, $this->rows(Dossier::class, DossierKind::SageDeposit));

        // Nothing waits any more: a second run makes nothing.
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('0 dépôt(s) Sage traité(s).', $tester->getDisplay());
    }

    public function testAWithdrawnDistributionTakesItsDepositsWithIt(): void
    {
        [$assignment, $lea, , $leaCopy] = $this->givenOnSage();
        $deposit = self::getContainer()->get(SageDeposits::class)->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-juste.txt'), 'avril.txt', $lea, $this->now);
        self::assertInstanceOf(SageDeposit::class, $deposit);
        self::getContainer()->get(SageDepositRunner::class)->make((int) $deposit->getId(), $this->now);
        $made = (int) $this->reload($deposit)->getDossier()?->getId();
        $assignment = $this->fresh($assignment);
        $distribution = $assignment->getDistribution();

        self::assertNull(self::getContainer()->get(Distributions::class)->withdraw($distribution, $distribution->getTitle(), $assignment->getGivenBy()));
        $this->entityManager->clear();
        self::assertSame(0, $this->rows(SageDeposit::class));
        self::assertNull($this->entityManager->find(Dossier::class, $made));
    }

    /** @return list<Entry> */
    private function validatedEntries(Dossier $dossier): array
    {
        return self::getContainer()->get(DossierContext::class)->within($dossier, fn (): array => $this->entityManager->getRepository(Entry::class)->findBy(['state' => EntryState::Validated], ['entryDate' => 'ASC', 'id' => 'ASC']));
    }

    private function thirdParty(Dossier $dossier, string $code): ?ThirdParty
    {
        return self::getContainer()->get(DossierContext::class)->within($dossier, fn (): ?ThirdParty => $this->entityManager->getRepository(ThirdParty::class)->findOneBy(['code' => $code]));
    }

    /**
     * The entity read again: making a deposit clears the entity manager.
     *
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function fresh(object $entity): object
    {
        $id = $this->entityManager->getClassMetadata($entity::class)->getIdentifierValues($entity);

        return $this->entityManager->find($entity::class, $id) ?? throw new \LogicException('The entity exists.');
    }

    private function reload(SageDeposit $deposit): SageDeposit
    {
        return $this->entityManager->find(SageDeposit::class, $deposit->getId()) ?? throw new \LogicException('The deposit exists.');
    }

    /** @param class-string $class */
    private function rows(string $class, ?DossierKind $kind = null): int
    {
        $criteria = null === $kind ? [] : ['kind' => $kind];

        return $this->entityManager->getRepository($class)->count($criteria);
    }
}
