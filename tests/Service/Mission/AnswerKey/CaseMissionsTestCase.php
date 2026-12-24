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
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierCases;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Mission\AnswerKey\DemoPayrollMissions;
use App\Service\Mission\AnswerKey\DemoSecondYearMissions;
use App\Service\Mission\AnswerKey\DemoYearMissions;
use App\Service\Mission\Correction\CorrectionBoard;
use App\Service\Mission\Correction\CorrectionCopy;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Regulatory\RegulatorySync;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the missions of a case are tested with (steps 9D.C, 9E.D): the mission given to a class of three students of its
 * own, the answer replayed by the third, the correction read for each. A test of a case names its folder.
 */
abstract class CaseMissionsTestCase extends KernelTestCase
{
    /** The case's folder of `fixtures/cases/`. */
    protected const string CASE = '';

    /** What tells the accounts and classes of one test from another's. */
    protected const string PREFIX = '';

    protected const string AT = '2026-12-07 09:00';

    protected static function onDossier(Dossier $dossier, \Closure $read): void
    {
        $container = self::getContainer();
        $dossier = self::reread($dossier);
        $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $read): void {
            $read($dossier, $container->get(PayslipBook::class));
        });
        $container->get(DossierContext::class)->reset();
    }

    /**
     * Gross and net to pay of the validated payslips of a month, for each number.
     *
     * @param list<string> $numbers
     *
     * @return list<string>
     */
    protected static function grossAndNet(PayslipBook $book, Dossier $dossier, string $month, array $numbers): array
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
    protected static function givePayroll(string $key): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable(self::AT);
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find(static::CASE) ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');

        $teacher = self::user('prof.'.static::PREFIX.'.'.$key, AccountKind::Teacher);
        $entityManager->persist($teacher);
        $number = random_int(2100, 8000);
        $year = new SchoolYear(new \DateTimeImmutable($number.'-09-01'), new \DateTimeImmutable(($number + 1).'-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 paie '.static::PREFIX.' '.$key, ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $dossiers = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $student = self::user('etu.'.static::PREFIX.'.'.$key.'.'.$letter, AccountKind::Student);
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

    /**
     * The fresh copy's: the mission's answer played by its student, its tasks ticked and handed in.
     */
    protected static function replayPayroll(Mission $mission, Distribution $distribution, Dossier $dossier, string $key): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find(static::CASE) ?? throw new \LogicException('The case is there.');
        $row = array_values(array_filter($container->get(DemoPayrollMissions::class)->from($source)->file()->missions, static fn (array $row): bool => $row['key'] === $key))[0];
        $dossier = self::reread($dossier);
        $student = $dossier->getOwner() ?? throw new \LogicException('A student’s copy.');
        $at = new \DateTimeImmutable(self::AT);
        $container->get(CurrentMission::class)->reset();
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $dossier, $row, $student, $at): void {
            $container->get(AnswerGestures::class)->play($dossier, $row['answer'], $student, $at, 'test');
            $container->get(EntityManagerInterface::class)->flush();
            $point = $container->get(StudentMissions::class)->submit($dossier, $student, $at);
            $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
        });
        $container->get(DossierContext::class)->reset();
    }

    protected static function board(Mission $mission, Distribution $distribution): CorrectionBoard
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');

        return $container->get(MissionCorrections::class)->read($assignment, new \DateTimeImmutable(self::AT));
    }

    protected static function copyOf(Mission $mission, Distribution $distribution, string $letter): CorrectionCopy
    {
        foreach (self::board($mission, $distribution)->copies as $copy) {
            if (str_ends_with($copy->name, '.'.$letter)) {
                return $copy;
            }
        }
        throw new \LogicException('No copy '.$letter.'.');
    }

    /** @return list<array{done: bool, ...}> */
    protected static function tasks(MissionAssignment $assignment, Dossier $dossier): array
    {
        $container = self::getContainer();
        $dossier = self::reread($dossier);
        $progress = $container->get(MissionProgressRepository::class)->findOneFor($assignment, $dossier);

        return $container->get(DossierContext::class)->within($dossier, static fn (): array => $container->get(MissionPlay::class)->tasks($assignment, $dossier, $progress));
    }

    /**
     * The rows of the answer key's queries, run on that dossier's books.
     *
     * @return list<list<list<?string>>>
     */
    protected static function results(MissionAssignment $assignment, Dossier $dossier): array
    {
        return array_map(static fn (array $one): array => $one['expected']->rows ?? [], self::getContainer()->get(SqlCorrections::class)->compare($assignment, self::reread($dossier)));
    }

    protected static function reread(Dossier $dossier): Dossier
    {
        return self::getContainer()->get(DossierRepository::class)->find($dossier->getId()) ?? throw new \LogicException('The copy is there.');
    }

    /**
     * @param class-string<DemoYearMissions|DemoSecondYearMissions> $class
     *
     * @return array{Mission, Distribution, list<Dossier>}
     */
    protected static function give(string $class, string $on, ClassLevel $level): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable(self::AT);
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find(static::CASE) ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        if ('year' === $on) {
            $installer->installYearTemplate('test', $at);
        }
        $template = ('year' === $on ? $installer->findYearTemplate() : $installer->findTemplate()) ?? throw new \LogicException('Installed.');

        $teacher = self::user('prof.'.static::PREFIX.'.'.$on, AccountKind::Teacher);
        $entityManager->persist($teacher);
        [$distribution, $dossiers] = self::distribute($template, $teacher, $level, $on);

        $service = $container->get($class)->from($source);
        $title = $service->file()->missions[0]['title'];
        self::assertFalse($service->isGiven($distribution));
        $missions = $service->give($distribution, true, $at, $title);
        self::assertCount(1, $missions);
        self::assertTrue($service->isGiven($distribution));

        return [$missions[0], $distribution, $dossiers];
    }

    /**
     * The template given to a class of three students, `a`, `b` and `c`, of its own.
     *
     * @return array{Distribution, list<Dossier>}
     */
    protected static function distribute(Dossier $template, User $teacher, ClassLevel $level, string $on): array
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        // What was read before is let go, and what is needed read again: a large unit of work makes every flush crawl.
        $entityManager->flush();
        $entityManager->clear();
        $template = self::reread($template);
        $teacher = null === $teacher->getId() ? $teacher : ($entityManager->find(User::class, $teacher->getId()) ?? $teacher);
        $at = new \DateTimeImmutable(self::AT);
        $number = random_int(2100, 8000);
        $year = new SchoolYear(new \DateTimeImmutable($number.'-09-01'), new \DateTimeImmutable(($number + 1).'-08-31'), $at);
        $schoolClass = new SchoolClass($year, 'BTS CG hf '.$on, $level, $at);
        $entityManager->persist($year);
        $entityManager->persist($schoolClass);
        $distribution = new Distribution($template, $teacher, $schoolClass, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $dossiers = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $student = self::user('etu.'.static::PREFIX.'.'.$on.'.'.$letter, AccountKind::Student);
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

    /**
     * The mission's answer made by the fresh copy's student: its gestures, or its queries saved and joined; handed in.
     *
     * @param class-string<DemoYearMissions|DemoSecondYearMissions> $class
     */
    protected static function replay(Mission $mission, Dossier $dossier, string $class): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find(static::CASE) ?? throw new \LogicException('The case is there.');
        $row = $container->get($class)->from($source)->file()->missions[0];
        $dossier = self::reread($dossier);
        $student = $dossier->getOwner() ?? throw new \LogicException('A student’s copy.');
        $at = new \DateTimeImmutable(self::AT);
        $container->get(CurrentMission::class)->reset();
        $container->get(DossierContext::class)->within($dossier, function () use ($container, $mission, $dossier, $row, $student, $at): void {
            $container->get(AnswerGestures::class)->play($dossier, $row['answerGestures'] ?? $row['answer'], $student, $at, 'test');
            if (isset($row['queries'])) {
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

    protected static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
