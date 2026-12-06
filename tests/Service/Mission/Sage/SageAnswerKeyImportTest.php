<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Sage;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\SageDeposit;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\Correction\DossierCorrections;
use App\Service\Mission\MissionRefused;
use App\Service\Mission\Sage\SageAnswerKeyImport;
use App\Service\Mission\Sage\SageDepositRunner;
use App\Service\Mission\Sage\SageDeposits;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The answer key imported from the teacher's Sage export (lot 8, step 8.8): the right export written
 * in the key's own dossier - five new entries, three already in the dossier of departure -, recorded,
 * then the right export of a student has no gap against it; a key already played, or already
 * imported, is refused whole and written nowhere; so is a mission played in Peyra's own right.
 */
final class SageAnswerKeyImportTest extends KernelTestCase
{
    use BuildsLedger;
    use GivesAMissionOnSage;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-06 10:00');
    }

    public function testTheRightExportBecomesTheAnswerKeyAndTheRightCopyHasNoGap(): void
    {
        [$assignment, $lea, , $leaCopy] = $this->givenOnSage();
        $container = self::getContainer();
        $mission = $assignment->getMission();
        $teacher = $assignment->getGivenBy();
        $copy = $container->get(AnswerKeys::class)->play($mission, $teacher, $this->now);

        $done = $container->get(SageAnswerKeyImport::class)->import($mission, self::fixture('sage100-vasseur-avril-juste.txt'), 'juste.txt', $teacher);
        self::assertSame(['written' => 5, 'present' => 239, 'setAside' => 0], $done);

        $key = $container->get(AnswerKeys::class)->record($mission, $teacher, $this->now);
        self::assertSame(['F26-0118', 'FT-2604-31022', 'FM-2026-0158', 'FA-2604-0131', 'DEL-2026-0016'], array_map(static fn (array $entry): string => $entry['document'], $key->getEntries()));
        self::assertSame(['validated'], array_values(array_unique(array_map(static fn (array $entry): string => $entry['state'], $key->getEntries()))));
        self::assertSame($copy->getId(), $key->getDossier()?->getId(), 'written in the key’s own dossier, no deposit dossier');

        $entityManager = $container->get(EntityManagerInterface::class);
        $deposit = $container->get(SageDeposits::class)->receive($assignment, $leaCopy, self::fixture('sage100-vasseur-avril-juste.txt'), 'juste.txt', $lea, $this->now);
        self::assertInstanceOf(SageDeposit::class, $deposit);
        self::assertTrue($container->get(SageDepositRunner::class)->make((int) $deposit->getId(), $this->now));
        $entityManager->clear();

        $assignment = $entityManager->find($assignment::class, $assignment->getId()) ?? throw new \LogicException();
        $leaCopy = $entityManager->find(Dossier::class, $leaCopy->getId()) ?? throw new \LogicException();
        $comparison = $container->get(DossierCorrections::class)->compare($assignment, $leaCopy);
        self::assertNotNull($comparison);
        self::assertSame([], $comparison->entries->gaps);
        self::assertSame([5, 5], [$comparison->entries->conformingCount(), $comparison->entries->expectedCount]);
    }

    public function testAKeyAlreadyPlayedOrAlreadyImportedIsRefusedWhole(): void
    {
        [$assignment] = $this->givenOnSage();
        $container = self::getContainer();
        $mission = $assignment->getMission();
        $teacher = $assignment->getGivenBy();
        $import = $container->get(SageAnswerKeyImport::class);

        // No dossier of the key yet.
        $this->refused(fn () => $import->import($mission, self::fixture('sage100-vasseur-avril-juste.txt'), 'juste.txt', $teacher), 'Jouez d’abord');

        $copy = $container->get(AnswerKeys::class)->play($mission, $teacher, $this->now);
        // A file refused by the reading: nothing written.
        $this->refused(fn () => $import->import($mission, self::fixture('sage100-vasseur-balance-avril.csv'), 'balance.csv', $teacher), 'ressemble à une balance');
        self::assertSame(0, $this->countAdded($copy));

        $import->import($mission, self::fixture('sage100-vasseur-avril-juste.txt'), 'juste.txt', $teacher);
        $before = $this->countAdded($copy);
        self::assertSame(5, $before);
        $this->refused(fn () => $import->import($mission, self::fixture('sage100-vasseur-avril-erreurs.txt'), 'erreurs.txt', $teacher), 'contient déjà des écritures');
        self::assertSame($before, $this->countAdded($copy));
    }

    /** @param \Closure(): mixed $call */
    private function refused(\Closure $call, string $sentence): void
    {
        $message = null;
        try {
            $call();
        } catch (MissionRefused $refused) {
            $message = $refused->errors['sage'] ?? '';
        }
        self::assertNotNull($message, 'The import should be refused.');
        self::assertStringContainsString($sentence, $message);
    }

    /**
     * The entries of the key's dossier beyond its baseline.
     *
     * @phpstan-impure
     */
    private function countAdded(Dossier $copy): int
    {
        $container = self::getContainer();
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['dossier' => $copy]) ?? throw new \LogicException();
        $rows = array_values($container->get(AnswerKeys::class)->entryRowsById($copy));

        return \count($rows) - \count($key->getBaseline());
    }
}
