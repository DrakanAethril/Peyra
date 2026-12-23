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
use App\Repository\Dossier\DossierRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\AnswerKey\DemoEInvoicingMissions;
use App\Service\Mission\Correction\CorrectionCopy;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The two e-invoicing missions of the demonstration (Vasseur Menuiserie), as TroisRivieresYearMissionsTest and
 * AlveoleYearMissionsTest hold those of their case: the answer replayed in an untouched copy and the first student's
 * play leave no gap, the second's shows each thing it forgot; and a record made before step 12.2, which knows
 * nothing of the 209, the 212 nor the credit notes of before the mission, keeps saying what it said.
 */
final class DemoEInvoicingMissionsTest extends KernelTestCase
{
    public function testTheRightCopiesHaveNoGapAndTheSecondPlayShowsItsErrors(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $installer = $container->get(DemoInstaller::class);
        $installer->installYearTemplate('test', $at);
        $template = $installer->findYearTemplate() ?? throw new \LogicException('Installed.');
        $teacher = self::user('prof.demo.einv', AccountKind::Teacher);
        $container->get(EntityManagerInterface::class)->persist($teacher);
        $missions = $container->get(DemoEInvoicingMissions::class);
        $file = $missions->file();

        foreach ($file->missions as $row) {
            [$distribution, $dossiers] = self::distribute($template, $teacher, ClassLevel::Second, $row['key']);
            $mission = $missions->give($distribution, $row['key'], true, $at) ?? throw new \LogicException('Given.');
            $copy = self::reread($dossiers[2]);
            $student = $copy->getOwner() ?? throw new \LogicException('A student’s copy.');
            $container->get(CurrentMission::class)->reset();
            $container->get(DossierContext::class)->within($copy, function () use ($container, $missions, $copy, $student, $mission, $row, $file, $at): void {
                $missions->gestures($copy, array_values(array_diff($row['answer'], ['customer_answers'])), $student, $at, $mission, $file->invoice);
                $container->get(EntityManagerInterface::class)->flush();
                $point = $container->get(StudentMissions::class)->submit($copy, $student, $at);
                $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
            });
            $container->get(DossierContext::class)->reset();

            $fresh = self::copyOf($mission, $distribution, 'c');
            self::assertSame([], $fresh->einvoicing?->gaps, $row['key'].' : le corrigé rejoué sur une copie neuve.');
            self::assertSame($fresh->einvoicing->expectedCount(), $fresh->einvoicing->conformingCount());
            self::assertSame([], self::copyOf($mission, $distribution, 'a')->einvoicing?->gaps, $row['key'].' : le premier jeu est juste.');
            self::assertSame('issue' === $row['key'] ? ['NotCancelled', 'NotCancelled', 'NotCollected', 'NotDeposited'] : ['AnswerDiffers', 'PeriodNotFiled'], self::typesOf($mission, $distribution));

            // A record of before: its three parts and their baseline are not there.
            $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]) ?? throw new \LogicException('Recorded.');
            foreach (['einvoicing', 'einvoicingBaseline'] as $field) {
                $property = new \ReflectionProperty($key, $field);
                $value = $property->getValue($key);
                self::assertIsArray($value);
                $property->setValue($key, array_diff_key($value, ['cancelled' => 0, 'completed' => 0, 'collected' => 0]));
            }
            self::assertSame([], self::copyOf($mission, $distribution, 'c')->einvoicing?->gaps);
            self::assertSame('issue' === $row['key'] ? ['NotCancelled', 'NotDeposited'] : ['AnswerDiffers', 'PeriodNotFiled'], self::typesOf($mission, $distribution), 'Ce que ce corrigé disait déjà.');
        }
    }

    /** @return list<string> the gaps of the second student's copy */
    private static function typesOf(Mission $mission, Distribution $distribution): array
    {
        $types = array_map(static fn ($gap): string => $gap->type->name, self::copyOf($mission, $distribution, 'b')->einvoicing->gaps ?? []);
        sort($types);

        return $types;
    }

    private static function reread(Dossier $dossier): Dossier
    {
        return self::getContainer()->get(DossierRepository::class)->find($dossier->getId()) ?? throw new \LogicException('The copy is there.');
    }

    /**
     * The template given to a class of three students, `a`, `b` and `c`, of its own.
     *
     * @return array{Distribution, list<Dossier>}
     */
    private static function distribute(Dossier $template, User $teacher, ClassLevel $level, string $on): array
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        // What was read before is let go, and what is needed read again: a large unit of work makes every flush crawl.
        $entityManager->flush();
        $entityManager->clear();
        $template = self::reread($template);
        $teacher = null === $teacher->getId() ? $teacher : ($entityManager->find(User::class, $teacher->getId()) ?? $teacher);
        $at = new \DateTimeImmutable('2026-12-07 09:00');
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
            $container->get(EInvoicePlatform::class)->receiveDue($dossier, $at); // as a distribution does
            $line = DistributionCopy::forStudent($distribution, $student);
            $line->markReady($dossier, $at);
            $entityManager->persist($line);
            $entityManager->flush();
            $dossiers[] = $dossier;
        }
        // Thousands of copied rows held in the unit of work make every later flush crawl: all is read again.
        $entityManager->clear();
        $distribution = $entityManager->find(Distribution::class, $distribution->getId()) ?? throw new \LogicException('Made.');

        return [$distribution, array_map(self::reread(...), $dossiers)];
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
