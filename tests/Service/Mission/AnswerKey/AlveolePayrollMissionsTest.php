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
use App\Service\Mission\AnswerKey\DemoPayrollMissions;
use App\Service\Mission\Correction\CorrectionBoard;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The three payroll missions of the case `fixtures/cases/alveole/` (step 9C.8, IDCC 1486), each given to a distribution of its
 * first template to three students: the answer key played in a copy and recorded, the first student's right play, the second's
 * with the expected mistakes, both handed in, and the answer replayed in the third's untouched copy, which the correction finds
 * without a gap. The amounts are the engine's on the installed model (the case's missions.md): M1, A03's August under art. 7.3
 * (maintenance 2 892,86 against a tenth of 2 756,92, bonus 289,29), Hugo's 6 h; the resignation of A14 (notice of three months,
 * art. 4.2; tenth 4 938,89 retained against 4 730,67, bonus 493,89, gross 5 569,45, net 4 014,88); the hiring of A06 (IC 1.2,
 * 6 days out of contract, gross 1 920,00, net 1 469,50).
 */
final class AlveolePayrollMissionsTest extends KernelTestCase
{
    public function testAugustMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give('august');
        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key, 'Le corrigé est enregistré.');

        self::replayAnswer($mission, $distribution, $dossiers[2], 'august');
        $context->within($container->get(DossierRepository::class)->find($dossiers[2]->getId()), function () use ($dossiers, $container): void {
            $dossier = $container->get(DossierRepository::class)->find($dossiers[2]->getId());
            $book = $container->get(PayslipBook::class);
            $rows = self::rows($book, $dossier, '2026-08-01');
            self::assertCount(12, $rows);
            self::assertSame([289286, 28929, 14340], [$rows['A03'][1310]['employeeAmount'], $rows['A03'][1350]['employeeAmount'], $rows['A05'][1100]['employeeAmount']]);
            self::assertSame(['4339.29', '3108.62', '3250.54', '2423.36'], self::grossAndNet($book, $dossier, '2026-08-01', ['A03', 'A05']));
            self::assertSame(['Forfait annuel en jours : 218 jours par an', "Forfait heures : 38\u{00A0}h\u{00A0}30 par semaine, 219 jours par an au plus", null], self::forfaits($book, $dossier, '2026-08-01', ['A03', 'A04', 'A05']));
        });
        $context->reset();

        $fresh = self::copyOf($mission, $distribution, 'c', 'august');
        self::assertSame([], $fresh->comparison?->entries->gaps, 'Le corrigé rejoué sur une copie neuve ne laisse aucun écart.');
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame(PositioningLevel::Mastered, $fresh->proposalFor('A4.3'));

        $right = self::copyOf($mission, $distribution, 'a', 'august');
        self::assertTrue($right->comparison?->submitted);
        self::assertSame([], $right->comparison->entries->gaps);

        $faulty = self::copyOf($mission, $distribution, 'b', 'august');
        self::assertTrue($faulty->comparison?->submitted);
        self::assertSame(0, $faulty->comparison->entries->conformingCount());
        self::assertNotSame([], $faulty->gaps);
        self::assertNotSame(PositioningLevel::Mastered, $faulty->proposalFor('A4.3'));
    }

    public function testResignationMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give('resignation');
        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key);
        self::assertSame(['A14'], array_column($key->getPayroll() ?? [], 'number'));

        self::replayAnswer($mission, $distribution, $dossiers[2], 'resignation');
        $context->within($container->get(DossierRepository::class)->find($dossiers[2]->getId()), function () use ($dossiers, $container): void {
            $dossier = $container->get(DossierRepository::class)->find($dossiers[2]->getId());
            $book = $container->get(PayslipBook::class);
            $rows = self::rows($book, $dossier, '2026-06-01');
            self::assertSame([493889, 49389], [$rows['A14'][1320]['employeeAmount'], $rows['A14'][1350]['employeeAmount']]);
            self::assertArrayNotHasKey(1520, $rows['A14'], 'Aucune indemnité de rupture : une démission.');
            self::assertSame(['5569.45', '4014.88'], self::grossAndNet($book, $dossier, '2026-06-01', ['A14']));
        });
        $context->reset();

        $fresh = self::copyOf($mission, $distribution, 'c', 'resignation');
        self::assertSame([], $fresh->comparison?->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame($fresh->payroll?->expectedCount, $fresh->payroll?->conformingCount);

        $right = self::copyOf($mission, $distribution, 'a', 'resignation');
        self::assertSame([], $right->comparison?->entries->gaps);
        self::assertSame($right->payroll?->expectedCount, $right->payroll?->conformingCount);

        // The notice counted a day too far, the maintenance paid and no holiday bonus.
        $faulty = self::copyOf($mission, $distribution, 'b', 'resignation');
        self::assertSame(['notice'], array_map(static fn ($gap): string => $gap->point, $faulty->payroll->gaps ?? []));
        self::assertSame(0, $faulty->comparison?->entries->conformingCount());
    }

    public function testHiringMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give('hiring');
        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key);
        self::assertSame(['A06'], array_column($key->getPayroll() ?? [], 'number'));

        self::replayAnswer($mission, $distribution, $dossiers[2], 'hiring');
        $context->within($container->get(DossierRepository::class)->find($dossiers[2]->getId()), function () use ($dossiers, $container): void {
            $dossier = $container->get(DossierRepository::class)->find($dossiers[2]->getId());
            $book = $container->get(PayslipBook::class);
            self::assertCount(13, self::rows($book, $dossier, '2026-09-01'));
            self::assertSame(['1920.00', '1469.50'], self::grossAndNet($book, $dossier, '2026-09-01', ['A06']));
            self::assertSame([null], self::forfaits($book, $dossier, '2026-09-01', ['A06']), 'La modalité 1 n’est pas un forfait.');
        });
        $context->reset();

        $fresh = self::copyOf($mission, $distribution, 'c', 'hiring');
        self::assertSame([], $fresh->comparison?->entries->gaps);
        self::assertSame([3, 3], [$fresh->payroll?->expectedCount, $fresh->payroll?->conformingCount], 'Niveau, modalité et essai de l’embauchée.');
        self::assertSame(PositioningLevel::Mastered, $fresh->proposalFor('A4.1'));

        $right = self::copyOf($mission, $distribution, 'a', 'hiring');
        self::assertSame([3, 3], [$right->payroll?->expectedCount, $right->payroll?->conformingCount]);

        $faulty = self::copyOf($mission, $distribution, 'b', 'hiring');
        self::assertSame(['level', 'modality', 'trialPeriod'], array_map(static fn ($gap): string => $gap->point, $faulty->payroll->gaps ?? []));
        self::assertSame(0, $faulty->comparison?->entries->conformingCount(), 'La santé de l’apprenti laissée sur son bulletin.');
    }

    /**
     * The forfait frozen on the validated payslips of a month, for each number.
     *
     * @param list<string> $numbers
     *
     * @return list<?string>
     */
    private static function forfaits(PayslipBook $book, Dossier $dossier, string $month, array $numbers): array
    {
        $found = [];
        foreach ($book->payslipsOf($dossier, new \DateTimeImmutable($month)) as $payslip) {
            $found[$payslip->getEmployee()->getRegistrationNumber()] = PayslipSnapshot::forfaitOf($payslip->getFrozen() ?? []);
        }

        return array_map(static fn (string $number): ?string => $found[$number], $numbers);
    }

    /**
     * Gross and net to pay of the validated payslips of a month, for each number.
     *
     * @param list<string> $numbers
     *
     * @return list<string>
     */
    private static function grossAndNet(PayslipBook $book, Dossier $dossier, string $month, array $numbers): array
    {
        $found = [];
        foreach ($book->payslipsOf($dossier, new \DateTimeImmutable($month)) as $payslip) {
            $snapshot = PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
            $found[$payslip->getEmployee()->getRegistrationNumber()] = [(string) $snapshot->gross->toDecimal(), (string) $snapshot->totals->netPay->toDecimal()];
        }

        return array_merge(...array_map(static fn (string $number): array => $found[$number], $numbers));
    }

    /**
     * The mission of that key given, with its plays, to a distribution of the case's first template for three students:
     * the third played nothing (his copy is the fresh one the answer is replayed on).
     *
     * @return array{Mission, Distribution, list<Dossier>}
     */
    private static function give(string $key): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find('alveole') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');

        $teacher = self::user('prof.alv.'.$key, AccountKind::Teacher);
        $entityManager->persist($teacher);
        $number = random_int(2100, 8000);
        $year = new SchoolYear(new \DateTimeImmutable($number.'-09-01'), new \DateTimeImmutable(($number + 1).'-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 paie '.$key, ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $dossiers = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $student = self::user('etu.alv.'.$key.'.'.$letter, AccountKind::Student);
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

        $service = $container->get(DemoPayrollMissions::class)->from($source);
        self::assertFalse($service->isGiven($distribution, $key));
        $missions = $service->give($distribution, $service->file(), true, $at, $key);
        self::assertCount(1, $missions);
        self::assertTrue($service->isGiven($distribution, $key));

        return [$missions[0], $distribution, $dossiers];
    }

    private static function board(Mission $mission, Distribution $distribution): CorrectionBoard
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');

        return $container->get(MissionCorrections::class)->read($assignment, new \DateTimeImmutable('2026-12-07 09:00'));
    }

    /**
     * The fresh copy's: the mission's answer played by its student, its tasks ticked and handed in.
     */
    private static function replayAnswer(Mission $mission, Distribution $distribution, Dossier $dossier, string $key): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find('alveole') ?? throw new \LogicException('The case is there.');
        $row = array_values(array_filter($container->get(DemoPayrollMissions::class)->from($source)->file()->missions, static fn (array $row): bool => $row['key'] === $key))[0];
        $dossier = $container->get(DossierRepository::class)->find($dossier->getId()) ?? throw new \LogicException('The copy is there.');
        $student = $dossier->getOwner() ?? throw new \LogicException('A student’s copy.');
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(CurrentMission::class)->reset();
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $dossier, $row, $student, $at): void {
            $container->get(AnswerGestures::class)->play($dossier, $row['answer'], $student, $at, 'test');
            $container->get(EntityManagerInterface::class)->flush();
            $point = $container->get(StudentMissions::class)->submit($dossier, $student, $at);
            $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
        });
        $container->get(DossierContext::class)->reset();
    }

    private static function copyOf(Mission $mission, Distribution $distribution, string $letter, string $key): \App\Service\Mission\Correction\CorrectionCopy
    {
        foreach (self::board($mission, $distribution)->copies as $copy) {
            if (str_ends_with($copy->name, '.'.$letter)) {
                return $copy;
            }
        }
        throw new \LogicException('No copy '.$letter.'.');
    }

    /**
     * The frozen payslips of a month by registration number, then by rubrique.
     *
     * @return array<string, array<int, array{code: string, base: string, employeeRate: string, employeeAmount: int, employerAmount: int}>>
     */
    private static function rows(PayslipBook $book, Dossier $dossier, string $month): array
    {
        $rows = [];
        foreach ($book->payslipsOf($dossier, new \DateTimeImmutable($month)) as $payslip) {
            $number = $payslip->getEmployee()->getRegistrationNumber();
            $rows[$number] ??= [];
            /** @var list<array{code: string, base: string, employeeRate: string, employeeAmount: int, employerAmount: int}> $frozen */
            $frozen = ($payslip->getFrozen() ?? [])['rows'] ?? [];
            foreach ($frozen as $row) {
                $rows[$number][(int) $row['code']] = $row;
            }
        }

        return $rows;
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
