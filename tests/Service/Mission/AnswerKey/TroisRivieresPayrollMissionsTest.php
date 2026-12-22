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
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The two payroll missions of the case `fixtures/cases/trois-rivieres/` (step 9B.8, IDCC 787), each given to a
 * distribution of its first template to three students: the answer key played in a copy and recorded, the first
 * student's play (handed in, with the mistake the case expects), the second's (under way), and the answer replayed in
 * the third's untouched copy, which the correction finds without a gap. The amounts are the case's (missions.md), the
 * texts': M1, T07's April under art. 7.3 (net kept: gross 1 688,00, net to pay 1 221,16; the legal 90 % would pay 560,69
 * of complement against the net kept), T06's 16 hours counted week by week (12 h at 10 %, 4 h at 25 %, art. 8.2.3.2);
 * M2, T08's retirement: indemnity 2,5 months of 2 264,43 = 5 661,08 (art. 6.2.4.1; the law's 1,5 month of 2 311,23 =
 * 3 466,85), tenth of 9 198,13 = 919,81 of paid leave, gross 8 845,32 and net 6 590,99.
 */
final class TroisRivieresPayrollMissionsTest extends KernelTestCase
{
    public function testAprilMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give('april');
        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key, 'Le corrigé est enregistré.');
        self::assertCount(1, $key->getEntries(), 'La paie d’avril seule.');

        self::replayAnswer($mission, $distribution, $dossiers[2], 'april');
        $container->get(DossierContext::class)->within($container->get(DossierRepository::class)->find($dossiers[2]->getId()), function () use ($dossiers, $container): void {
            $dossier = $container->get(DossierRepository::class)->find($dossiers[2]->getId());
            $book = $container->get(PayslipBook::class);
            $rows = self::rows($book, $dossier, '2026-04-01');
            self::assertCount(11, $rows);
            self::assertSame([19147, 7253], [$rows['T06'][1101]['employeeAmount'], $rows['T06'][1100]['employeeAmount']]);
            self::assertSame(['1688.00', '1221.16', '2464.00', '1876.49'], self::grossAndNet($book, $dossier, '2026-04-01', ['T07', 'T06']));
            self::assertCount(1, $container->get(PayrollPosting::class)->standing($dossier, 'PAIE-2026-04'));
        });
        $context->reset();

        $fresh = self::copyOf($mission, $distribution, 'c', 'april');
        self::assertTrue($fresh->comparison?->submitted);
        self::assertSame([], $fresh->comparison->entries->gaps, 'Le corrigé rejoué sur une copie neuve ne laisse aucun écart.');
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame([1, 1], [$fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount()]);
        self::assertSame(PositioningLevel::Mastered, $fresh->proposalFor('A4.3'));

        // The legal sick pay applied: T07's gross, so the entry, differ.
        $done = self::copyOf($mission, $distribution, 'a', 'april');
        self::assertTrue($done->comparison?->submitted);
        self::assertSame(0, $done->comparison->entries->conformingCount());
        self::assertNotSame([], $done->gaps);
        self::assertNotSame(PositioningLevel::Mastered, $done->proposalFor('A4.3'));

        $under = self::copyOf($mission, $distribution, 'b', 'april');
        self::assertFalse($under->comparison?->submitted);
        self::assertSame(0, $under->comparison->entries->conformingCount());
    }

    public function testRetirementMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give('retirement');
        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key);
        self::assertSame(['T08', 'T12'], array_column($key->getPayroll() ?? [], 'number'));

        self::replayAnswer($mission, $distribution, $dossiers[2], 'retirement');
        $context->within($container->get(DossierRepository::class)->find($dossiers[2]->getId()), function () use ($dossiers, $container): void {
            $dossier = $container->get(DossierRepository::class)->find($dossiers[2]->getId());
            $book = $container->get(PayslipBook::class);
            $rows = self::rows($book, $dossier, '2026-09-01');
            self::assertCount(11, $rows);
            self::assertSame([566108, 91981], [$rows['T08'][1520]['employeeAmount'], $rows['T08'][1320]['employeeAmount']]);
            self::assertSame(['8845.32', '6590.99'], self::grossAndNet($book, $dossier, '2026-09-01', ['T08']));
            self::assertSame(3289, $rows['T04'][1015]['employeeAmount'], '3 ans au 04/09 : 3 × 131,54 / 12.');
            self::assertCount(1, $container->get(PayrollPosting::class)->standing($dossier, 'PAIE-2026-09'));
        });
        $context->reset();

        $fresh = self::copyOf($mission, $distribution, 'c', 'retirement');
        self::assertTrue($fresh->comparison?->submitted);
        self::assertSame([], $fresh->comparison->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame($fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount());
        self::assertSame([4, 4], [$fresh->payroll?->expectedCount, $fresh->payroll?->conformingCount], 'Préavis et indemnité de T08, coefficient et essai de T12.');
        self::assertSame(PositioningLevel::Mastered, $fresh->proposalFor('A4.1'));

        // The legal indemnity: 2 311,23 × 1,5 = 3 466,85 instead of 5 661,08.
        $done = self::copyOf($mission, $distribution, 'a', 'retirement');
        self::assertTrue($done->comparison?->submitted);
        self::assertSame([4, 3], [$done->payroll?->expectedCount, $done->payroll?->conformingCount]);
        self::assertSame(0, $done->comparison->entries->conformingCount());

        $under = self::copyOf($mission, $distribution, 'b', 'retirement');
        self::assertFalse($under->comparison?->submitted);
        self::assertSame([4, 2], [$under->payroll?->expectedCount, $under->payroll?->conformingCount]);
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
        $source = $container->get(DossierCases::class)->find('trois-rivieres') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');

        $teacher = self::user('prof.paie.'.$key, AccountKind::Teacher);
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
            $student = self::user('etu.paie.'.$key.'.'.$letter, AccountKind::Student);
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
        $source = $container->get(DossierCases::class)->find('trois-rivieres') ?? throw new \LogicException('The case is there.');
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
