<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Entity\Dossier\Dossier;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Entity\Mission\SageDeposit;
use App\Enum\Mission\FollowState;
use App\Enum\Mission\MissionModule;
use App\Enum\Mission\MissionTool;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Mission\MissionStartRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\AnswerKeys;
use App\Service\Mission\Correction\DossierCorrections;
use App\Service\Mission\Correction\EntryRows;
use App\Service\Mission\Correction\Gap;
use App\Service\Mission\Correction\LiasseCorrections;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\MissionStarts;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\Follow\MissionActivity;
use App\Service\Mission\Follow\MissionFollowBoard;
use App\Service\Mission\MissionAssignments;
use App\Service\Mission\MissionSheet;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Mission\Sage\SageDepositRunner;
use App\Service\Mission\Sage\SageDeposits;
use App\Tests\Service\Mission\Sage\GivesAMissionOnSage;
use App\Tests\Support\BuildsLedger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The compared correction of a copy played on Sage (lot 8, step 8.7; conception § 15): « Avril sur
 * Sage » on the demonstration, its answer key the five purchases of April played in Peyra. The copy
 * is read in its latest deposit; the right export has no gap, the export with typical errors
 * (tests/Fixtures/Sage/LISEZ-MOI.md) exactly the gaps it made, the entry its deposit set aside counted
 * missing; a copy with no deposit is not compared; a second mission on Sage starts where the first
 * one's deposit left the student.
 */
final class SageCorrectionTest extends KernelTestCase
{
    use BuildsLedger;
    use GivesAMissionOnSage;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->now = new \DateTimeImmutable('2026-12-06 10:00');
    }

    public function testTheRightExportHasNoGapAndTheOtherExactlyItsOwn(): void
    {
        [$assignment, $lea, $hugo, $leaCopy, $hugoCopy] = $this->givenOnSage();
        $this->answerKey($assignment->getMission(), $assignment->getGivenBy(), [
            ['F26-0118', '2026-04-01', ['601400 D 628', '445660 D 125.60', '401000/F0002 C 753.60']],
            ['FT-2604-31022', '2026-04-02', ['626000 D 98', '445660 D 19.60', '401000/F0011 C 117.60']],
            ['FM-2026-0158', '2026-04-03', ['601300 D 800.10', '445660 D 160.02', '401000/F0004 C 960.12']],
            ['FA-2604-0131', '2026-04-06', ['601000 D 2565', '445660 D 513', '401000/F0001 C 3078']],
            ['DEL-2026-0016', '2026-04-08', ['622600 D 2400', '445660 D 480', '401000/F0013 C 2880']],
        ]);
        $corrections = self::getContainer()->get(DossierCorrections::class);

        // Nothing deposited: « non déposée », nothing compared.
        self::assertNull($corrections->compare($assignment, $leaCopy));

        $right = $this->deposit($assignment, $leaCopy, $lea, 'sage100-vasseur-avril-juste.txt');
        $wrong = $this->deposit($this->fresh($assignment), $this->fresh($hugoCopy), $this->fresh($hugo), 'sage100-vasseur-avril-erreurs.txt');
        [$assignment, $leaCopy, $hugoCopy] = [$this->fresh($assignment), $this->fresh($leaCopy), $this->fresh($hugoCopy)];

        $clean = $corrections->compare($assignment, $leaCopy);
        self::assertNotNull($clean);
        self::assertSame([], $clean->entries->gaps);
        self::assertSame([5, 5], [$clean->entries->conformingCount(), $clean->entries->expectedCount]);
        self::assertTrue($clean->submitted, 'the deposit is the hand-in');
        self::assertSame($right->getId(), $clean->sageDeposit?->getId());
        self::assertSame(0, $clean->pieces->toFind(), 'the pièces are not compared on Sage');
        self::assertTrue($clean->isClean());

        // The deposit copies the copy: every fingerprint of the mission's start is in it, only the five purchases are not.
        $start = self::getContainer()->get(MissionStartRepository::class)->findOneFor($assignment, $leaCopy);
        self::assertNotNull($start);
        $deposited = self::getContainer()->get(MissionStarts::class)->entryFingerprints($right->getDossier() ?? throw new \LogicException());
        self::assertCount(\count($start->getEntries()) + 5, $deposited);
        self::assertSame([], array_diff($start->getEntries(), $deposited));
        self::assertCount(5, $clean->submittedEntries);

        $errors = $corrections->compare($assignment, $hugoCopy);
        self::assertNotNull($errors);
        self::assertSame($wrong->getId(), $errors->sageDeposit?->getId());
        self::assertSame([
            // F26-0118 on 607000 (60700000 in Sage).
            ['account', 0, '601400', null, '601400', '607000'],
            // FT-2604-31022 entered twice: one pièce, so one entry with every amount doubled.
            ['amount', 1, '626000', null, '9800', '19600'],
            ['amount', 1, '445660', null, '1960', '3920'],
            ['amount', 1, '401000', 'F0011', '-11760', '-23520'],
            // The Miroiterie's VAT at 10 %.
            ['amount', 2, '445660', null, '16002', '8001'],
            ['amount', 2, '401000', 'F0004', '-96012', '-88011'],
            // The sawmill on the third party the student created in Sage, created in the deposit as F0022.
            ['third_party', 3, '401000', 'F0001', 'F0001', 'F0022'],
            // DEL-2026-0016, unbalanced, set aside: missing.
            ['missing_entry', 4, null, null, null, null],
        ], array_map(static fn (Gap $gap): array => [$gap->type->value, $gap->entry, $gap->account, $gap->thirdParty, $gap->expected, $gap->found], $errors->entries->gaps));
        self::assertSame(0, $errors->entries->conformingCount(), 'each of the five entries has its gap');

        // The copy's panel: the set-aside entry's reason beside the missing entry.
        $board = self::getContainer()->get(MissionCorrections::class)->read($assignment, $this->now);
        $hugoSheet = $board->copies[$board->position((int) $hugoCopy->getId()) ?? -1];
        self::assertNotNull($hugoSheet->proposal);
        $missing = array_values(array_filter(self::getContainer()->get(MissionCorrections::class)->panels($assignment, $hugoSheet), static fn (array $panel): bool => $panel['missing']));
        self::assertCount(1, $missing);
        self::assertSame(['Écriture manquante : pièce DEL-2026-0016', 'Écartée du dépôt Sage : L’écriture n’est pas équilibrée : écart de 80,00 au crédit.'], array_slice($missing[0]['notes'], -2));

        // Neither the queries nor the return are compared on Sage.
        self::assertFalse(SqlCorrections::concerns($assignment));
        self::assertNull(self::getContainer()->get(LiasseCorrections::class)->compare($assignment, $hugoCopy));
    }

    /**
     * A second mission on Sage given once the first was deposited: the export carries April again, and
     * the deposit writes it again; the start of the second mission holds it, so only what the student
     * added since is compared.
     */
    public function testASecondMissionOnSageStartsWhereTheFirstDepositLeftTheStudent(): void
    {
        [$assignment, $lea, , $leaCopy] = $this->givenOnSage();
        $this->deposit($assignment, $leaCopy, $lea, 'sage100-vasseur-avril-juste.txt');
        $assignment = $this->fresh($assignment);
        $teacher = $assignment->getGivenBy();
        $container = self::getContainer();

        $sheet = $container->get(MissionSheet::class);
        $template = $assignment->getMission()->getTemplate() ?? throw new \LogicException('The mission has its template.');
        $may = $sheet->create($template, 'Mai sur Sage', $teacher, $this->now);
        $sheet->describe($may, 'Mai sur Sage', 'Une facture de mai, saisie dans Sage.', [MissionModule::Documents->value, MissionModule::Accounting->value], $teacher, MissionTool::Sage);
        $this->answerKey($may, $teacher, [['F26-0201', '2026-05-04', ['601400 D 100', '445660 D 20', '401000/F0002 C 120']]]);
        $second = $container->get(MissionAssignments::class)->give($may, $this->fresh($assignment)->getDistribution(), new \DateTimeImmutable('2026-12-27 18:00'), $teacher, $this->now);

        $file = self::fixture('sage100-vasseur-avril-juste.txt')
            ."AC\tAchats\t245\t20260504\t60140000\tAchats de quincaillerie\t\t\tF26-0201\t20260504\tQuincaillerie Faure F26-0201\t100,00\t0,00\t\t\t20260505\t\t\r\n"
            ."AC\tAchats\t245\t20260504\t44566000\tTVA deductible\t\t\tF26-0201\t20260504\tQuincaillerie Faure F26-0201\t20,00\t0,00\t\t\t20260505\t\t\r\n"
            ."AC\tAchats\t245\t20260504\t40100000\tFournisseurs\t401FAUR\tQuincaillerie Faure\tF26-0201\t20260504\tQuincaillerie Faure F26-0201\t0,00\t120,00\t\t\t20260505\t\t\r\n";
        $deposit = $container->get(SageDeposits::class)->receive($second, $this->fresh($leaCopy), $file, 'mai.txt', $this->fresh($lea), $this->now);
        self::assertInstanceOf(SageDeposit::class, $deposit);
        self::assertTrue($container->get(SageDepositRunner::class)->make((int) $deposit->getId(), $this->now));
        $deposit = $this->fresh($deposit);
        self::assertSame(6, $deposit->getReport()['written'], 'April is written again in the second deposit');

        $comparison = $container->get(DossierCorrections::class)->compare($this->fresh($second), $this->fresh($leaCopy));
        self::assertNotNull($comparison);
        self::assertSame([], $comparison->entries->gaps, 'the first mission’s purchases are not « en trop » in the second');
        self::assertCount(1, $comparison->submittedEntries);
        self::assertSame($deposit->getId(), $comparison->sageDeposit?->getId());
        // Its rows are read as the correction reads every dossier.
        self::assertCount(\count($container->get(EntryRows::class)->byId($deposit->getDossier() ?? throw new \LogicException())), $container->get(MissionStarts::class)->entryFingerprints($deposit->getDossier()));
    }

    /** The live follow-up detects no activity in a Sage copy: the work is done in Sage, never « bloqué ». */
    public function testASageCopyIsNeverBlockedInTheFollowUp(): void
    {
        [$assignment, , , $leaCopy] = $this->givenOnSage();
        $missions = self::getContainer()->get(StudentMissions::class);
        foreach ([60, 45, 30, 15, 2] as $minutes) {
            $missions->noteActivity($assignment, $leaCopy, 0, $this->now->modify('-'.$minutes.' minutes'));
        }
        $progress = self::getContainer()->get(MissionProgressRepository::class)->findOneFor($assignment, $leaCopy);
        self::assertNotNull($progress);
        self::assertNotNull(MissionActivity::blockedMinutes($progress->getLastActiveAt(), $progress->getActiveSince(), $progress->getProgressedAt(), false, $this->now), 'in Peyra, an hour without progress is « bloqué »');

        $row = array_values(array_filter(self::getContainer()->get(MissionFollowBoard::class)->read($assignment, $this->now)->rows, static fn ($row): bool => $row->dossier->getId() === $leaCopy->getId()))[0];
        self::assertNull($row->blockedMinutes);
        self::assertNotSame(FollowState::Blocked, $row->state);
    }

    /**
     * The mission's answer key: its copy played with these purchases (pièce, day, lines), then recorded.
     *
     * @param list<array{0: string, 1: string, 2: list<string>}> $entries
     */
    private function answerKey(Mission $mission, User $teacher, array $entries): void
    {
        $answerKeys = self::getContainer()->get(AnswerKeys::class);
        $copy = $answerKeys->play($mission, $teacher, $this->now);
        self::getContainer()->get(DossierContext::class)->within($copy, function () use ($copy, $entries): void {
            foreach ($entries as [$piece, $day, $lines]) {
                $this->entry($copy, 'ACH', $day, $piece, $lines);
            }
        });
        $answerKeys->record($mission, $teacher, $this->now);
    }

    private function deposit(MissionAssignment $assignment, Dossier $copy, User $by, string $fixture): SageDeposit
    {
        $deposit = self::getContainer()->get(SageDeposits::class)->receive($assignment, $copy, self::fixture($fixture), $fixture, $by, $this->now);
        self::assertInstanceOf(SageDeposit::class, $deposit);
        self::assertTrue(self::getContainer()->get(SageDepositRunner::class)->make((int) $deposit->getId(), $this->now));

        return $this->fresh($deposit);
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
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $id = $entityManager->getClassMetadata($entity::class)->getIdentifierValues($entity);

        return $entityManager->find($entity::class, $id) ?? throw new \LogicException('The entity exists.');
    }
}
