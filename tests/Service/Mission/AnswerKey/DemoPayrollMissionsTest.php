<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Payroll\ExitReason;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\DemoPayrollMissions;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A payroll mission installed from its file (step 9A.14): the minimal one of tests/Fixtures/Payroll - Élodie Masson hired
 * on 15/04/2026 at TAM-N6E1 on a trial of 2 months, Lucie Perrin's resignation to 30/04, the payroll of April from the
 * card to its entry - created on the demonstration's first template, its answer key played at 30/04 through the
 * payroll's doors and recorded; then played the same way by a student on a fresh copy, handed in, and compared: the
 * correction finds no gap, neither in the entries nor in the payroll (the pièces of April the template carries for lot 2's
 * mission are left untreated by both, and stay its gaps).
 */
final class DemoPayrollMissionsTest extends KernelTestCase
{
    public function testTheMinimalMissionIsInstalledPlayedAndComparedWithoutGap(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $context = $container->get(DossierContext::class);
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $installer = $container->get(DemoInstaller::class);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');

        $teacher = self::user('prof.paie.mission', AccountKind::Teacher);
        $student = self::user('etu.paie.mission', AccountKind::Student);
        $entityManager->persist($teacher);
        $entityManager->persist($student);
        $year = new SchoolYear(new \DateTimeImmutable('2045-09-01'), new \DateTimeImmutable('2046-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 missions de paie', ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $dossier = new Dossier(DossierKind::Student, $template->getCompany(), $template->getDossierDate(), $student, $year, $at, $teacher);
        $dossier->comesFrom($template, $teacher);
        $entityManager->persist($dossier);
        $entityManager->flush();
        $container->get(DossierCopier::class)->copy($template, $dossier, CopyKind::Template);
        $line = DistributionCopy::forStudent($distribution, $student);
        $line->markReady($dossier, $at);
        $entityManager->persist($line);
        $entityManager->flush();

        $file = DemoPayrollMissionFile::read(\dirname(__DIR__, 3).'/Fixtures/Payroll/payroll_missions_minimal.yaml');
        $missions = $container->get(DemoPayrollMissions::class)->give($distribution, $file, true, $at);
        self::assertCount(1, $missions);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $missions[0]]);
        self::assertNotNull($key, 'Le corrigé est enregistré.');
        self::assertSame(['S010', 'S012'], array_column($key->getPayroll() ?? [], 'number'), 'Le corrigé attend la sortie et l’embauche.');

        $context->within($dossier, function () use ($dossier, $container): void {
            self::assertSame('2026-04-30', $dossier->getDossierDate()->format('Y-m-d'));
            $employees = $container->get(EmployeeRepository::class);
            $masson = $employees->findOneByNumber($dossier, 'S012') ?? throw new \LogicException('Élodie Masson is hired.');
            self::assertSame('TAM-N6E1', $masson->termsAt(new \DateTimeImmutable('2026-04-30'))->getAgreementLevel());
            self::assertSame('2 mois', $masson->getTrialPeriod());
            $perrin = $employees->findOneByNumber($dossier, 'S010') ?? throw new \LogicException('Lucie Perrin is there.');
            self::assertSame(ExitReason::Resignation, $perrin->getExitReason());
            $book = $container->get(PayslipBook::class);
            self::assertSame('2026-05-01', $book->month($dossier)->format('Y-m-d'), 'Avril est clos.');
            $april = new \DateTimeImmutable('2026-04-01');
            $payslips = $book->payslipsOf($dossier, $april);
            $paid = $book->employeesOf($dossier, $april);
            self::assertCount(12, $paid, 'Les dix d’avant, Yanis Chabert et Élodie Masson.');
            foreach ($paid as $employee) {
                self::assertTrue(($payslips[(int) $employee->getId()] ?? null)?->isValidated(), $employee->getRegistrationNumber());
            }
            self::assertCount(1, $container->get(PayrollPosting::class)->standing($dossier, 'PAIE-2026-04'), 'L’écriture de paie d’avril est au brouillard.');
        });
        $context->reset();

        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($missions[0], $distribution) ?? throw new \LogicException('Given.');
        $board = $container->get(MissionCorrections::class)->read($assignment, $at);
        self::assertCount(1, $board->copies);
        $copy = $board->copies[0];
        self::assertNotNull($copy->comparison);
        self::assertTrue($copy->comparison->submitted);
        // The entries: April's payroll entry expected and found the same; nothing else expected, nothing extra.
        self::assertSame([], $copy->comparison->entries->gaps, 'Le corrigé rejoué sur une copie neuve ne laisse aucun écart d’écriture.');
        self::assertSame([], $copy->comparison->entries->extraEntries());
        self::assertGreaterThan(0, $copy->comparison->entries->expectedCount);
        self::assertSame($copy->comparison->entries->expectedCount, $copy->comparison->entries->conformingCount());
        // The only gaps are the template's: the pièces of April with the errors lot 2's mission slipped into them (mission.yaml), which this mission does not treat.
        self::assertSame([], array_values(array_filter(array_column($copy->gaps, 'text'), static fn (string $text): bool => !str_contains($text, 'non repéré'))));
        self::assertNotNull($copy->payroll);
        // Élodie Masson's level and trial period, Lucie Perrin's exit (a resignation pays no indemnity).
        self::assertSame([3, 3], [$copy->payroll->expectedCount, $copy->payroll->conformingCount]);
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
