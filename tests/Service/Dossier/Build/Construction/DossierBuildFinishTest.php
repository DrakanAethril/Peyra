<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Build\Construction;

use App\Entity\Dossier\Dossier;
use App\Entity\Dossier\DossierBuild;
use App\Entity\Dossier\DossierBuildChunk;
use App\Entity\Dossier\RestorePoint;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DossierBuildChunkState;
use App\Enum\Dossier\DossierBuildState;
use App\Enum\Dossier\RestorePointOrigin;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\EntryBasis;
use App\Repository\Dossier\DossierBuildChunkRepository;
use App\Service\Accounting\Ledger\EntryScope;
use App\Service\Accounting\Ledger\LedgerReader;
use App\Service\Dossier\Build\Check\DossierBuildCheck;
use App\Service\Dossier\Build\Construction\BuildPublication;
use App\Service\Dossier\Build\Construction\DossierBuildChecking;
use App\Service\Dossier\Build\Construction\DossierBuildRefused;
use App\Service\Dossier\Build\Construction\DossierBuildRunner;
use App\Service\Dossier\Build\Construction\DossierBuilds;
use App\Service\Dossier\Build\Validation\BuildRefusal;
use App\Service\Dossier\Copy\CopyPlan;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\DossierContext;
use App\Service\Shared\Storage\StorageGate;
use App\Tests\Support\CanonicalDossierExport;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;

/**
 * The end of a construction (lot 10, step 10.10, conception § 17.5.5 to § 17.5.7): « Terminer et contrôler » - what it
 * asks for -, the automatic check rehearsed in a transaction always rolled back (the template's rows identical before and
 * after), green on the corpus `mini` and red with the right sentence on a construction falsified on purpose; publication
 * with the teacher's attestation, abandonment with the title typed, and a return before a chunk that gives the earlier
 * balance back.
 */
final class DossierBuildFinishTest extends KernelTestCase
{
    private const string AT = '2026-12-09 10:00';

    private EntityManagerInterface $entityManager;
    private User $teacher;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->teacher = new User('uid:finisseur', 'finisseur', 'Finisseur', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher'], new \DateTimeImmutable('2026-01-01'));
        $this->entityManager->persist($this->teacher);
        $this->entityManager->flush();
    }

    /**
     * `mini` with its mission: finished, checked green without leaving a trace in the template, then published - after a
     * refusal naming the attestation missing -, its step points deleted, its template an ordinary one.
     */
    public function testMiniIsCheckedGreenLeavesNoTraceAndIsPublished(): void
    {
        $build = $this->mini(['missions']);
        $this->builds()->finish($this->teacher(), $this->build($build), 12, new \DateTimeImmutable(self::AT));
        self::assertSame(DossierBuildState::Checking, $this->build($build)->getState());
        self::assertTrue($this->template($build)->isBuildReadOnly());

        $this->print($build);
        $before = $this->export($build);
        $date = $this->template($build)->getDossierDate();
        self::assertTrue(self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT)));

        $checked = $this->build($build);
        $check = $checked->getLastCheck() ?? [];
        self::assertSame(DossierBuildState::ToReview, $checked->getState(), json_encode($check, \JSON_UNESCAPED_UNICODE | \JSON_PRETTY_PRINT) ?: '');
        self::assertTrue($check['green'] ?? false);
        self::assertCount(9, \is_array($check['lines'] ?? null) ? $check['lines'] : []);
        self::assertEquals($before, $this->export($build), 'Le contrôle ne laisse rien dans le modèle.');
        self::assertEquals($date, $this->template($build)->getDossierDate());
        self::assertFalse($this->template($build)->isBuildReadOnly());

        $recap = $this->builds()->publication($this->build($build));
        self::assertTrue($recap->publishable);
        self::assertSame('Boulangerie Lumen SARL', $recap->company);
        self::assertContains('S001 Marc Fournil', $recap->employees);
        try {
            $this->builds()->publish($this->teacher(), $this->build($build), true, false, 12, new \DateTimeImmutable(self::AT));
            self::fail('Publier sans la seconde attestation est refusé.');
        } catch (DossierBuildRefused $refused) {
            self::assertStringContainsString(BuildPublication::NO_REAL_DATA, $refused->getMessage());
        }

        $this->builds()->publish($this->teacher(), $this->build($build), true, true, 12, new \DateTimeImmutable(self::AT));
        self::assertSame(DossierBuildState::Published, $this->build($build)->getState());
        $template = $this->template($build);
        self::assertNull($template->getBuildState(), 'Le modèle publié est un modèle ordinaire.');
        self::assertSame([], $this->entityManager->getRepository(RestorePoint::class)->findBy(['dossier' => $template, 'origin' => RestorePointOrigin::BuildStep]));
    }

    /**
     * A construction falsified by hand: a sale of January whose VAT line is moved onto its revenue (the CA3 no longer
     * squares with 4457) and an employee without a NIR (the DSN's preparatory state refuses him): red, with those
     * sentences, « À corriger ».
     */
    public function testAFalsifiedConstructionIsRedWithItsSentences(): void
    {
        $build = $this->mini();
        $template = $this->template($build);
        $connection = self::getContainer()->get(Connection::class);
        $line = $connection->fetchAssociative("SELECT l.id, l.entry_id FROM entry_line l JOIN account a ON a.id = l.account_id JOIN entry e ON e.id = l.entry_id WHERE e.dossier_id = ? AND a.number LIKE '4457%' AND e.entry_date < '2026-02-01' ORDER BY l.id LIMIT 1", [$template->getId()]);
        self::assertIsArray($line);
        $connection->executeStatement('UPDATE entry_line SET credit = credit + 1000 WHERE id = ?', [$line['id']]);
        $connection->executeStatement("UPDATE entry_line l JOIN account a ON a.id = l.account_id SET l.credit = l.credit - 1000 WHERE l.entry_id = ? AND a.number LIKE '7%' AND l.credit >= 1000 LIMIT 1", [$line['entry_id']]);
        $connection->executeStatement("UPDATE employee SET nir = NULL WHERE dossier_id = ? AND registration_number = 'S001'", [$template->getId()]);
        $this->entityManager->clear();
        $this->teacher = $this->entityManager->find(User::class, $this->teacher->getId()) ?? throw new \LogicException('The teacher is there.');

        $this->builds()->finish($this->teacher(), $this->build($build), null, new \DateTimeImmutable(self::AT));
        $this->print($build);
        self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT));

        $checked = $this->build($build);
        self::assertSame(DossierBuildState::ToCorrect, $checked->getState());
        $lines = [];
        foreach (\is_array($checked->getLastCheck()['lines'] ?? null) ? $checked->getLastCheck()['lines'] : [] as $row) {
            if (\is_array($row) && \is_string($row['code'] ?? null)) {
                $lines[$row['code']] = \is_array($row['faults'] ?? null) ? implode(' ', array_filter($row['faults'], 'is_string')) : '';
            }
        }
        self::assertStringContainsString('Janvier 2026 : la CA3 ne se cadre pas sur les comptes 4456 et 4457', $lines[DossierBuildCheck::VAT] ?? '');
        self::assertStringContainsString('DSN de', $lines[DossierBuildCheck::PAYROLL] ?? '');
        self::assertSame('', $lines[DossierBuildCheck::BANK] ?? null);

        try {
            $this->builds()->publish($this->teacher(), $this->build($build), true, true, null, new \DateTimeImmutable(self::AT));
            self::fail('Un contrôle rouge ne se publie pas.');
        } catch (DossierBuildRefused $refused) {
            self::assertStringContainsString('un contrôle vert (la construction est « À corriger »)', $refused->getMessage());
        }
    }

    /**
     * A check that stops on an error of Peyra's - here a rehearsal asked while another runs - is one red line, logged:
     * the construction goes « À corriger », and app:dossier-build:advance no longer runs it every minute (step 10.R1).
     */
    public function testACheckThatStopsIsRedAndNotRunAgain(): void
    {
        $build = $this->mini();
        $this->builds()->finish($this->teacher(), $this->build($build), null, new \DateTimeImmutable(self::AT));
        $this->print($build);
        $gate = self::getContainer()->get(StorageGate::class);
        $gate->close();
        try {
            self::assertTrue(self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT)));
        } finally {
            $gate->open();
        }

        $checked = $this->build($build);
        self::assertSame(DossierBuildState::ToCorrect, $checked->getState());
        $lines = \is_array($checked->getLastCheck()['lines'] ?? null) ? $checked->getLastCheck()['lines'] : [];
        self::assertCount(1, $lines);
        self::assertSame(['code' => 'CHECK', 'label' => 'Contrôle automatique', 'green' => false, 'faults' => ['Le contrôle s’est arrêté sur une erreur de Peyra : A rehearsal does not run inside another one.'], 'note' => 'Relancez le contrôle ; si l’erreur revient, signalez-la.'], $lines[0] ?? null);
        self::assertFalse($this->template($build)->isBuildReadOnly());
        self::assertFalse(self::getContainer()->get(DossierBuildChecking::class)->run((int) $build->getId(), new \DateTimeImmutable(self::AT)), 'Une construction « À corriger » n’est plus contrôlée seule.');
    }

    /** A return before February's operations gives January's balance back; the chunks after are « revenus ». */
    public function testARewindBeforeTheSecondMonthGivesTheFirstMonthBack(): void
    {
        $build = $this->builds()->create($this->teacher(), $this->json('societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01'] as $chunk) {
            $this->add($build, $this->json($chunk));
        }
        $january = $this->balance($build);
        $date = $this->template($build)->getDossierDate();
        $february = $this->add($build, $this->json('operations-2026-02'));
        $februaryDate = $this->template($build)->getDossierDate()->format('Y-m-d');
        $this->add($build, $this->json('paie-2026-02'));
        self::assertNotEquals($january, $this->balance($build));

        $back = $this->builds()->rewind($this->teacher(), $this->build($build), $february->getRank(), 12, new \DateTimeImmutable(self::AT));

        self::assertSame(2, $back);
        self::assertEquals($january, $this->balance($build), 'La balance redevient celle de janvier.');
        self::assertEquals($date, $this->template($build)->getDossierDate());
        $states = array_map(static fn (DossierBuildChunk $chunk): DossierBuildChunkState => $chunk->getState(), $this->chunks($build));
        self::assertSame([DossierBuildChunkState::Installed, DossierBuildChunkState::Installed, DossierBuildChunkState::Installed, DossierBuildChunkState::Installed, DossierBuildChunkState::Installed, DossierBuildChunkState::Rewound, DossierBuildChunkState::Rewound], $states);
        self::assertCount(5, $this->entityManager->getRepository(RestorePoint::class)->findBy(['dossier' => $this->template($build), 'origin' => RestorePointOrigin::BuildStep]));

        // February comes again, from where the construction now stands.
        $this->add($build, $this->json('operations-2026-02'));
        self::assertSame($februaryDate, $this->template($build)->getDossierDate()->format('Y-m-d'));
    }

    /** « Terminer » names what is missing; « Abandonner » asks for the title and deletes the template with its missions. */
    public function testFinishAsksForTheMonthsAndAbandonDeletesEverything(): void
    {
        $build = $this->builds()->create($this->teacher(), $this->json('societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build);
        $this->advance($build);
        $this->add($build, $this->json('ouverture'));
        try {
            $this->builds()->finish($this->teacher(), $this->build($build), 12, new \DateTimeImmutable(self::AT));
            self::fail('Une construction sans scénario ne se termine pas.');
        } catch (DossierBuildRefused $refused) {
            self::assertSame('La construction n’est pas complète : il manque le morceau `scenario`.', $refused->getMessage());
        }
        foreach (['scenario', 'paie-2026-01', 'operations-2026-01'] as $chunk) {
            $this->add($build, $this->json($chunk));
        }
        try {
            $this->builds()->finish($this->teacher(), $this->build($build), 12, new \DateTimeImmutable(self::AT));
            self::fail('Une construction sans février ne se termine pas.');
        } catch (DossierBuildRefused $refused) {
            self::assertStringContainsString('il manque les mois jusqu’à la date du dossier (28/02/2026), opérations et paie', $refused->getMessage());
        }

        $template = $this->template($build);
        $title = $template->getLibraryTitle();
        self::assertSame(\sprintf('Tapez « %s » exactement pour abandonner cette construction.', $title), $this->builds()->abandon($this->teacher(), $this->build($build), 'autre chose'));
        $templateId = $template->getId();
        $held = self::getContainer()->get(LockFactory::class)->createLock(DossierBuildRunner::lockName((int) $build->getId()));
        self::assertTrue($held->acquire());
        self::assertSame('La construction est occupée (un morceau s’installe ou s’imprime, ou le contrôle tourne) : abandonnez dans un moment.', $this->builds()->abandon($this->teacher(), $this->build($build), $title), 'Une passe, une impression ou un contrôle en cours n’est jamais effacé sous lui.');
        $held->release();
        self::assertNull($this->builds()->abandon($this->teacher(), $this->build($build), $title));
        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Dossier::class, $templateId));
        self::assertNull($this->entityManager->find(DossierBuild::class, $build->getId()));
        self::assertSame([], $this->entityManager->getRepository(Mission::class)->findBy(['author' => $this->teacher->getId()]));
    }

    /**
     * `mini` installed to its end state, plus the chunks named.
     *
     * @param list<string> $more
     */
    private function mini(array $more = []): DossierBuild
    {
        $build = $this->builds()->create($this->teacher(), $this->json('societe'), 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuild::class, $build, $build instanceof BuildRefusal ? $build->message : '');
        $this->advance($build);
        foreach (['ouverture', 'scenario', 'paie-2026-01', 'operations-2026-01', 'operations-2026-02', 'paie-2026-02', ...$more] as $chunk) {
            $this->add($build, $this->json($chunk));
        }

        return $build;
    }

    /** The teacher as the unit of work holds him now: the check clears it. */
    private function teacher(): User
    {
        return $this->teacher = $this->entityManager->find(User::class, $this->teacher->getId()) ?? throw new \LogicException('The teacher is there.');
    }

    private function add(DossierBuild $build, string $json): DossierBuildChunk
    {
        $chunk = $this->builds()->add($this->teacher(), $this->build($build), $json, 12, new \DateTimeImmutable(self::AT));
        self::assertInstanceOf(DossierBuildChunk::class, $chunk, $chunk instanceof BuildRefusal ? $chunk->path.' : '.$chunk->message : '');
        $this->advance($build);
        $installed = $this->chunks($build)[$chunk->getRank() - 1];
        self::assertSame(DossierBuildChunkState::Installed, $installed->getState(), (string) $installed->getFailure());

        return $installed;
    }

    private function advance(DossierBuild $build): void
    {
        $runner = self::getContainer()->get(DossierBuildRunner::class);
        for ($i = 0; $i < 20 && $runner->pass((int) $build->getId(), new \DateTimeImmutable(self::AT)); ++$i) {
        }
    }

    /** The print passes app:dossier-build:advance runs before a check. */
    private function print(DossierBuild $build): void
    {
        $this->advance($build);
        self::assertNull(self::getContainer()->get(DossierBuildChunkRepository::class)->findPrinting($this->build($build)));
    }

    /** @return array<string, list<array<string, mixed>>> the template's rows, its trail aside */
    private function export(DossierBuild $build): array
    {
        $container = self::getContainer();
        $export = (new CanonicalDossierExport($container->get(Connection::class), $container->get(CopyPlan::class), $container->get(DossierCopier::class)))->of($this->template($build), CopyKind::Snapshot);
        unset($export['audit_event']);

        return $export;
    }

    /** @return array<string, array{int, int}> debit and credit by account number, drafts included */
    private function balance(DossierBuild $build): array
    {
        $template = $this->template($build);

        return self::getContainer()->get(DossierContext::class)->within($template, static function () use ($template): array {
            $balance = [];
            foreach (self::getContainer()->get(LedgerReader::class)->trialBalance($template, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'), EntryScope::WithDrafts) as $row) {
                $balance[$row->account->getNumber()] = [$row->totals->debit->cents, $row->totals->credit->cents];
            }
            ksort($balance);

            return $balance;
        });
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

    private function json(string $chunk): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/Build/mini/'.$chunk.'.json');
    }
}
