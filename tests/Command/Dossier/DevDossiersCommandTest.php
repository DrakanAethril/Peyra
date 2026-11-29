<?php

declare(strict_types=1);

namespace App\Tests\Command\Dossier;

use App\Entity\Identity\Enrolment;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\TeacherClass;
use App\Entity\Identity\User;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EnrolmentOrigin;
use App\Enum\Identity\EntryBasis;
use App\Repository\Analytics\CostStudyRepository;
use App\Repository\Dossier\DistributionRepository;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:dev:dossiers gives each student placed this year their own Menuiserie Vasseur, once, through a
 * distribution whose author is the class's teacher (review 2.12a): never a distribution nobody follows;
 * the distribution plays the mission of lot 2 with its answer key (review 2.12b).
 */
final class DevDossiersCommandTest extends KernelTestCase
{
    public function testEachPlacedStudentGetsOneDossier(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:dev:dossiers'));
        // As in development, the millésimes are installed first: the demonstration's DPAE reads them (step 4.2b).
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-01-01');
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $year->markCurrent();
        $class = new SchoolClass($year, 'BTS CG 1', ClassLevel::First, $at);
        $manon = new User('uid:manon', 'manon.chevalier', 'Manon Chevalier', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-1'], $at);
        foreach ([$year, $class, $manon, new Enrolment($manon, $class, EnrolmentOrigin::Directory, $at, null)] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();

        // Without a teacher in the class, nothing is distributed: a distribution always has its author.
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('aucun enseignant dans la classe', $tester->getDisplay());
        self::assertSame([], self::getContainer()->get(DossierRepository::class)->findForStudent($manon));

        $durand = new User('uid:durand', 'prof.durand', 'Sophie Durand', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-1'], $at);
        // The install cleared the entity manager: the class is read again.
        $class = $entityManager->find(SchoolClass::class, $class->getId()) ?? throw new \LogicException('The class exists.');
        $entityManager->persist($durand);
        $entityManager->persist(new TeacherClass($durand, $class, $at, null));
        $entityManager->flush();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 dossier créé', $tester->getDisplay());
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Chaque étudiant placé a déjà son dossier', $tester->getDisplay());

        $manon = $entityManager->find(User::class, $manon->getId()) ?? throw new \LogicException('Manon exists.');
        $dossiers = self::getContainer()->get(DossierRepository::class)->findForStudent($manon);
        self::assertCount(1, $dossiers);
        self::assertSame($year->getId(), $dossiers[0]->getSchoolYear()?->getId(), 'The install clears the entity manager: compared by id.');
        self::assertTrue($dossiers[0]->getSourceTemplate()?->isTemplate());
        $distributions = self::getContainer()->get(DistributionRepository::class)->findAll();
        self::assertCount(1, $distributions);
        self::assertSame('prof.durand', $distributions[0]->getAuthor()?->getLogin(), 'The class’s teacher follows it.');

        // Review 2.12b: the mission of lot 2 (mission.yaml) given once, its answer key played - the
        // five invoices of April posted, the doublon set aside -, the dossier moved to 10/04/2026,
        // and the first student of the class handing it in after playing it well.
        $assignments = self::getContainer()->get(MissionAssignmentRepository::class)->findAll();
        self::assertCount(1, $assignments);
        self::assertSame('Avril, de la pièce à l’écriture', $assignments[0]->getMission()->getTitle());
        $answerKey = self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneByMission($assignments[0]->getMission());
        self::assertTrue($answerKey?->isRecorded());
        self::assertCount(5, $answerKey->getEntries());
        self::assertSame('2026-04-10', $dossiers[0]->getDossierDate()->format('Y-m-d'));
        self::assertTrue(self::getContainer()->get(MissionProgressRepository::class)->findOneFor($assignments[0], $dossiers[0])?->isSubmitted());
    }

    /**
     * Review 5.8: a second-year class plays the two missions of lot 5 (second_year_missions.yaml) instead
     * of lot 2's - the SQL mission, then the costs, the latest given; their answer keys recorded (the
     * three queries; the study written in the copy); the first student hands both in, the second keeps
     * missions.md's threshold and misses two queries of three, which the correction counts as gaps.
     */
    public function testTheSecondYearPlaysTheMissionsOfLotFive(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:dev:dossiers'));
        self::getContainer()->get(RegulatorySync::class)->run(new \DateTimeImmutable('2026-11-28 10:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-01-01');
        $year = new SchoolYear(new \DateTimeImmutable('2026-09-01'), new \DateTimeImmutable('2027-08-31'), $at);
        $year->markCurrent();
        $class = new SchoolClass($year, 'BTS CG 2', ClassLevel::Second, $at);
        $lea = new User('uid:lea', 'lea.boyer', 'Léa Boyer', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
        $camille = new User('uid:camille', 'camille.dufour', 'Camille Dufour', AccountKind::Student, EntryBasis::StudentGroup, ['student', 'cg-2'], $at);
        $martin = new User('uid:martin', 'prof.martin', 'Jean-Pierre Martin', AccountKind::Teacher, EntryBasis::TeacherGroup, ['teacher', 'cg-2'], $at);
        foreach ([$year, $class, $lea, $camille, $martin, new Enrolment($lea, $class, EnrolmentOrigin::Directory, $at, null), new Enrolment($camille, $class, EnrolmentOrigin::Directory, $at, null), new TeacherClass($martin, $class, $at, null)] as $entity) {
            $entityManager->persist($entity);
        }
        $entityManager->flush();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Mission « Coût de revient et seuil de rentabilité » donnée à BTS CG 2', $tester->getDisplay());

        $assignments = self::getContainer()->get(MissionAssignmentRepository::class)->findBy([], ['id' => 'ASC']);
        // Then the year's template with the two missions of lot 3 (review 3.9), a distribution of its own.
        self::assertSame(['Requêtes SQL sur le dossier', 'Coût de revient et seuil de rentabilité', 'TVA du mois', 'Travaux d’inventaire et clôture'], array_map(static fn ($assignment): string => $assignment->getMission()->getTitle(), $assignments));
        $answerKeys = self::getContainer()->get(MissionAnswerKeyRepository::class);
        self::assertCount(3, $answerKeys->findOneByMission($assignments[0]->getMission())?->getQueries() ?? []);
        $copy = $answerKeys->findOneByMission($assignments[1]->getMission())?->getDossier() ?? throw new \LogicException('The answer key is played.');
        $studies = self::getContainer()->get(DossierContext::class)->within($copy, static fn (): array => array_map(static fn ($study): string => $study->getLabel(), self::getContainer()->get(CostStudyRepository::class)->findBy([], ['id' => 'ASC'])));
        self::assertContains('Coûts du premier trimestre (corrigé)', $studies);

        $lea = $entityManager->find(User::class, $lea->getId()) ?? throw new \LogicException('Léa exists.');
        $camille = $entityManager->find(User::class, $camille->getId()) ?? throw new \LogicException('Camille exists.');
        $leaDossier = self::getContainer()->get(DossierRepository::class)->findForStudent($lea)[0];
        $camilleDossier = self::getContainer()->get(DossierRepository::class)->findForStudent($camille)[0];
        $progress = self::getContainer()->get(MissionProgressRepository::class);
        // Ranked by their sort name, « Camille Dufour » then « Léa Boyer » here (no directory surname).
        self::assertTrue($progress->findOneFor($assignments[0], $camilleDossier)?->isSubmitted());
        self::assertTrue($progress->findOneFor($assignments[1], $camilleDossier)?->isSubmitted());
        self::assertTrue($progress->findOneFor($assignments[0], $leaDossier)?->isSubmitted());
        self::assertSame('Coût de revient et seuil de rentabilité', self::getContainer()->get(CurrentMission::class)->of($leaDossier)?->getTitle(), 'The latest given is played.');

        $corrections = self::getContainer()->get(SqlCorrections::class);
        self::assertSame(0, SqlCorrections::misses($corrections->compare($assignments[0], $camilleDossier)));
        self::assertSame(2, SqlCorrections::misses($corrections->compare($assignments[0], $leaDossier)), 'Seven clients where five are asked, and no query for the payment delay.');

        // The copies' list keeps a handed-in copy's count, read at its « Rendu » point (step 7.5): the
        // second reading writes no base.
        $pool = self::getContainer()->get(self::sqlCorrectionsPool());
        self::assertInstanceOf(ArrayAdapter::class, $pool);
        $pool->clear();
        self::assertSame(0, $corrections->missesOf($assignments[0], $camilleDossier));
        self::assertSame(2, $corrections->missesOf($assignments[0], $leaDossier));
        $kept = array_map(static fn (mixed $value): mixed => \is_string($value) ? unserialize($value) : $value, array_values($pool->getValues()));
        self::assertSame([0, 2], $kept, 'Both copies are handed in: both counts are kept.');
        self::assertSame(2, $corrections->missesOf($assignments[0], $leaDossier), 'Read back from what was kept.');
    }

    /**
     * Declared `string` on purpose: PHPStan reads the dev container, where the pool stores to the
     * filesystem; the test one is an array (config/packages/cache.yaml).
     */
    private static function sqlCorrectionsPool(): string
    {
        return 'peyra.sql_corrections';
    }
}
