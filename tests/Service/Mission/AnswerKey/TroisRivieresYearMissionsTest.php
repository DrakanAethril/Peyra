<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\PositioningLevel;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Mission\AnswerKey\DemoSecondYearMissions;
use App\Service\Mission\AnswerKey\DemoYearMissions;
use App\Service\Mission\Correction\CorrectionCopy;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Regulatory\RegulatorySync;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The year's and second-year missions of the case `fixtures/cases/trois-rivieres/` (step 9B.9), each given to a
 * distribution of the template it names to three students: the answer key played in a copy and recorded, the first
 * student's play (handed in, with the mistake the case expects), the second's (under way), and the answer replayed in
 * the third's untouched copy, which the correction finds without a gap. M3, March's CA3 on the receipts: 80 675,00 of
 * fees, 16 135,00 collected, 2 946,10 deductible, 13 189 of VAT due (missions.md). M4, the hours of the statement
 * (13 840 productive) and the books after the inventory.
 */
final class TroisRivieresYearMissionsTest extends KernelTestCase
{
    public function testVatOnReceiptsMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoYearMissions::class, 'first', ClassLevel::First);
        $container = self::getContainer();
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key, 'Le corrigé est enregistré.');
        self::assertCount(1, $key->getEntries(), 'La liquidation de mars seule.');
        $lines = [];
        foreach ($key->getEntries()[0]['lines'] as $line) {
            $lines['c'.$line['account']] = [$line['debit'], $line['credit']];
        }
        self::assertSame([1613500, 0], $lines['c445710']);
        self::assertSame([0, 294610], $lines['c445660']);
        self::assertSame([0, 1318900], $lines['c445510']);

        self::replay($mission, $dossiers[2], DemoYearMissions::class);
        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertTrue($fresh->comparison?->submitted);
        self::assertSame([], $fresh->comparison->entries->gaps, 'Le corrigé rejoué sur une copie neuve ne laisse aucun écart.');
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame([1, 1], [$fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount()]);
        self::assertSame(PositioningLevel::Mastered, $fresh->proposalFor('A3.2'));

        // The CA3 read on the invoices: the liquidation differs.
        $done = self::copyOf($mission, $distribution, 'a');
        self::assertTrue($done->comparison?->submitted);
        self::assertSame([1, 0], [$done->comparison->entries->expectedCount, $done->comparison->entries->conformingCount()]);
        self::assertNotSame([], $done->gaps);
        self::assertSame(PositioningLevel::NotAcquired, $done->proposalFor('A3.2'));

        $under = self::copyOf($mission, $distribution, 'b');
        self::assertFalse($under->comparison?->submitted);
        self::assertSame(0, $under->comparison->entries->conformingCount());
    }

    public function testProfitabilityMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoSecondYearMissions::class, 'year', ClassLevel::Second);
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');

        // The answer key's queries on a student's books: the full hourly cost, the five first clients.
        $expected = self::results($assignment, $dossiers[1]);
        self::assertSame([['69.69']], $expected[0]);
        self::assertSame(['C0900', 'C0117', 'C0118', 'C0124', 'C0106'], array_column($expected[1], 0));
        self::assertSame(['759510', '48890', '35990', '27600', '21240'], array_column($expected[1], 2));

        self::replay($mission, $dossiers[2], DemoSecondYearMissions::class);
        $sql = $container->get(SqlCorrections::class);
        self::assertSame(0, $sql->missesOf($assignment, self::reread($dossiers[2])), 'Le corrigé rejoué sur une copie neuve.');
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[0])), 'Les charges indirectes oubliées.');
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[1])), 'La requête du coût manque.');
        self::assertTrue(self::copyOf($mission, $distribution, 'a')->comparison?->submitted);
        self::assertFalse(self::copyOf($mission, $distribution, 'b')->comparison?->submitted);
    }

    /**
     * The rows of the answer key's queries, run on that dossier's books.
     *
     * @return list<list<list<?string>>>
     */
    private static function results(\App\Entity\Mission\MissionAssignment $assignment, Dossier $dossier): array
    {
        return array_map(static fn (array $one): array => $one['expected']->rows ?? [], self::getContainer()->get(SqlCorrections::class)->compare($assignment, self::reread($dossier)));
    }

    private static function reread(Dossier $dossier): Dossier
    {
        return self::getContainer()->get(DossierRepository::class)->find($dossier->getId()) ?? throw new \LogicException('The copy is there.');
    }

    /**
     * @param class-string<DemoYearMissions|DemoSecondYearMissions> $class
     *
     * @return array{Mission, Distribution, list<Dossier>}
     */
    private static function give(string $class, string $on, ClassLevel $level): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find('trois-rivieres') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        if ('year' === $on) {
            $installer->installYearTemplate('test', $at);
        }
        $template = ('year' === $on ? $installer->findYearTemplate() : $installer->findTemplate()) ?? throw new \LogicException('Installed.');

        $teacher = self::user('prof.annee.'.$on, AccountKind::Teacher);
        $entityManager->persist($teacher);
        $number = random_int(2100, 8000);
        $year = new SchoolYear(new \DateTimeImmutable($number.'-09-01'), new \DateTimeImmutable(($number + 1).'-08-31'), $at);
        $schoolClass = new SchoolClass($year, 'BTS CG année '.$on, $level, $at);
        $entityManager->persist($year);
        $entityManager->persist($schoolClass);
        $distribution = new Distribution($template, $teacher, $schoolClass, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $dossiers = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $student = self::user('etu.annee.'.$on.'.'.$letter, AccountKind::Student);
            $entityManager->persist($student);
            $dossier = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, $at, $teacher);
            $dossier->comesFrom($template, $teacher);
            $entityManager->persist($dossier);
            $entityManager->flush();
            $container->get(DossierCopier::class)->copy($template, $dossier, CopyKind::Template);
            $line = DistributionCopy::forStudent($distribution, $student);
            $line->markReady($dossier, $at);
            $entityManager->persist($line);
            $entityManager->flush();
            $dossiers[] = $dossier;
        }

        $service = $container->get($class)->from($source);
        $title = $service->file()->missions[0]['title'];
        self::assertFalse($service->isGiven($distribution));
        $missions = $service->give($distribution, true, $at, $title);
        self::assertCount(1, $missions);
        self::assertTrue($service->isGiven($distribution));

        return [$missions[0], $distribution, $dossiers];
    }

    /**
     * The mission's answer made by the fresh copy's student: its gestures, or its queries saved and joined; handed in.
     *
     * @param class-string<DemoYearMissions|DemoSecondYearMissions> $class
     */
    private static function replay(Mission $mission, Dossier $dossier, string $class): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find('trois-rivieres') ?? throw new \LogicException('The case is there.');
        $row = $container->get($class)->from($source)->file()->missions[0];
        $dossier = self::reread($dossier);
        $student = $dossier->getOwner() ?? throw new \LogicException('A student’s copy.');
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(CurrentMission::class)->reset();
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $mission, $dossier, $row, $student, $at): void {
            if (isset($row['answer'])) {
                $container->get(AnswerGestures::class)->play($dossier, $row['answer'], $student, $at, 'test');
            } else {
                $keys = [];
                foreach ($mission->getTasks() as $rank => $task) {
                    $keys[$row['tasks'][$rank]['key']] = $task['key'];
                }
                $path = $container->get(SqlDatabaseFile::class)->write($dossier);
                foreach ($row['queries'] as $key => $text) {
                    $saved = $container->get(SqlQueries::class)->save($dossier, null, $key, $text, SqlDatabaseFile::run($path, $text)->toArray(), $keys[$key], $student);
                    self::assertSame([], $saved['errors']);
                }
                unlink($path);
            }
            $container->get(EntityManagerInterface::class)->flush();
            $point = $container->get(StudentMissions::class)->submit($dossier, $student, $at);
            $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
        });
        $container->get(DossierContext::class)->reset();
    }

    private static function copyOf(Mission $mission, Distribution $distribution, string $letter): CorrectionCopy
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        foreach ($container->get(MissionCorrections::class)->read($assignment, new \DateTimeImmutable('2026-12-07 09:00'))->copies as $copy) {
            if (str_ends_with($copy->name, '.'.$letter)) {
                return $copy;
            }
        }
        throw new \LogicException('No copy '.$letter.'.');
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
