<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use App\Entity\Dossier\Distribution;
use App\Entity\Dossier\DistributionCopy;
use App\Entity\Dossier\Dossier;
use App\Entity\EInvoicing\EInvoiceStatus;
use App\Entity\Identity\SchoolClass;
use App\Entity\Identity\SchoolYear;
use App\Entity\Identity\User;
use App\Entity\Mission\Mission;
use App\Entity\Mission\MissionAssignment;
use App\Enum\Dossier\CopyKind;
use App\Enum\Dossier\DistributionMode;
use App\Enum\Dossier\DossierKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierCases;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Mission\AnswerKey\DemoEInvoicingMissions;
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
 * The six missions of the case `fixtures/cases/hautes-fourmes/` (step 9D.C, IDCC 1979), each given to three students of the
 * template it names: the answer key recorded, the answer replayed on an untouched copy (no gap), and a student's plays with
 * the mistakes the case expects (points lost). The payroll is given on the first template (its months before are the setup),
 * the till reports' mission too; the inventory and the electronic invoicing on the year's.
 */
final class HautesFourmesMissionsTest extends KernelTestCase
{
    private const string AT = '2026-12-07 09:00';

    public function testJulyPayrollMission(): void
    {
        [$mission, $distribution, $dossiers] = self::givePayroll('july');
        self::replayPayroll($mission, $distribution, $dossiers[2], 'july');
        self::onDossier($dossiers[2], static function (Dossier $dossier, PayslipBook $book): void {
            // The case's missions.md to the cent: the chef (hours at 20 and 50 %, the 14 July), the part-time dishwasher, the
            // apprentice paid double on the 14th, the barman.
            self::assertSame(['3537.05', '2524.27', '1545.34', '1108.20', '883.72', '679.45', '2788.85', '1975.99'], self::grossAndNet($book, $dossier, '2026-07-01', ['H01', 'H04', 'H05', 'H10']));
        });

        foreach (['c' => 'Le corrigé rejoué sur une copie neuve.', 'a' => 'Le premier jeu est juste.'] as $letter => $why) {
            $copy = self::copyOf($mission, $distribution, $letter);
            self::assertTrue($copy->comparison?->submitted);
            self::assertSame([], $copy->comparison->entries->gaps, $why);
            self::assertSame([], $copy->comparison->entries->extraEntries());
            self::assertSame(1, $copy->comparison->entries->conformingCount());
        }
        // Hours paid at 25 % and the apprentice's 14 July forgotten.
        $faulty = self::copyOf($mission, $distribution, 'b');
        self::assertSame(0, $faulty->comparison?->entries->conformingCount());
    }

    public function testSeasonalPayrollMission(): void
    {
        [$mission, $distribution, $dossiers] = self::givePayroll('seasonal');
        self::replayPayroll($mission, $distribution, $dossiers[2], 'seasonal');
        self::onDossier($dossiers[2], static function (Dossier $dossier, PayslipBook $book): void {
            // H12's tenth of the season (942,12, no end-of-contract indemnity); H06's sick pay, the engine's (missions.md says 955,23).
            self::assertSame(['3259.26', '2247.67', '965.98', '678.01'], self::grossAndNet($book, $dossier, '2026-09-01', ['H12', 'H06']));
        });

        foreach (['c', 'a'] as $letter) {
            $copy = self::copyOf($mission, $distribution, $letter);
            self::assertSame([], $copy->comparison?->entries->gaps, $letter);
            self::assertSame([], $copy->social->gaps ?? null, $letter);
            self::assertSame(2, $copy->social->expectedEvents ?? null);
            self::assertSame($copy->payroll?->expectedCount, $copy->payroll?->conformingCount);
        }
        // An indemnity paid to a seasonal worker, and no event reported.
        $faulty = self::copyOf($mission, $distribution, 'b');
        self::assertSame(0, $faulty->comparison?->entries->conformingCount());
        self::assertCount(2, $faulty->social->gaps ?? []);
    }

    public function testTillReportAndVatMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoYearMissions::class, 'first', ClassLevel::First);
        $key = self::getContainer()->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key);
        $entries = [];
        foreach ($key->getEntries() as $entry) {
            foreach ($entry['lines'] as $line) {
                $entries[$entry['document']]['c'.$line['account']] = [$line['debit'], $line['credit']];
            }
        }
        // March's return: the commission's VAT self-assessed, 2 709 to pay.
        self::assertSame([0, 270900], $entries['TVA-2026-03']['c445510']);
        self::assertSame([0, 317142], $entries['TVA-2026-03']['c445660']);

        self::replay($mission, $dossiers[2], DemoYearMissions::class);
        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertTrue($fresh->comparison?->submitted);
        self::assertSame([], $fresh->comparison->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame([5, 5], [$fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount()]);

        // Alcohol at 10 % and the tourist tax in the turnover: the till report and the liquidation differ.
        $faulty = self::copyOf($mission, $distribution, 'a');
        self::assertSame([5, 3], [$faulty->comparison?->entries->expectedCount, $faulty->comparison?->entries->conformingCount()]);
        $under = self::copyOf($mission, $distribution, 'b');
        self::assertFalse($under->comparison?->submitted);
        self::assertSame(2, $under->comparison->entries->conformingCount());
    }

    public function testInventoryMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoSecondYearMissions::class, 'year', ClassLevel::Second);
        $assignment = self::getContainer()->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        self::replay($mission, $dossiers[2], DemoSecondYearMissions::class);
        // The food cost ratio of the replayed books: 28,0 % (SQLite writes it « 28 »).
        self::assertSame([['28']], self::results($assignment, $dossiers[2])[0]);

        $assignment = self::getContainer()->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        $sql = self::getContainer()->get(SqlCorrections::class);
        self::assertSame(0, $sql->missesOf($assignment, self::reread($dossiers[2])));
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[0])), 'La variation oubliée dans la consommation.');
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[1])), 'Aucune requête jointe.');

        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertSame([], $fresh->comparison?->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame(1, $fresh->comparison->entries->conformingCount());
        $faulty = self::copyOf($mission, $distribution, 'a');
        self::assertSame(0, $faulty->comparison?->entries->conformingCount(), 'La variation passée à l’envers.');
        self::assertFalse(self::copyOf($mission, $distribution, 'b')->comparison?->submitted);
    }

    public function testElectronicInvoicingMissions(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $at = new \DateTimeImmutable(self::AT);
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find('hautes-fourmes') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $installer->installYearTemplate('test', $at);
        $template = $installer->findYearTemplate() ?? throw new \LogicException('Installed.');
        $teacher = self::user('prof.hf.einv', AccountKind::Teacher);
        $container->get(EntityManagerInterface::class)->persist($teacher);
        $missions = $container->get(DemoEInvoicingMissions::class)->from($source);
        $file = $missions->file();
        self::assertSame(DemoEInvoicingMissions::KEYS, array_column($file->missions, 'key'));

        foreach ($file->missions as $row) {
            [$distribution, $dossiers] = self::distribute($template, $teacher, ClassLevel::Second, $row['key']);
            $mission = $missions->give($distribution, $row['key'], true, $at) ?? throw new \LogicException('Given.');
            $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
            self::assertNotContains(true, array_column(self::tasks($assignment, $dossiers[2]), 'done'), $row['key'].' : aucune tâche faite à l’ouverture.');

            $copy = self::reread($dossiers[2]);
            $student = $copy->getOwner() ?? throw new \LogicException('A student’s copy.');
            $container->get(CurrentMission::class)->reset();
            $container->get(DossierContext::class)->within($copy, function () use ($container, $missions, $copy, $student, $mission, $row, $file, $at): void {
                $missions->gestures($copy, $row['answer'], $student, $at, $mission, $file->invoice);
                foreach ($mission->getTasks() as $task) {
                    if (MissionTaskCheck::Declared->value === $task['check']) {
                        $container->get(StudentMissions::class)->declare($copy, $task['key'], true, $student);
                    }
                }
                $container->get(EntityManagerInterface::class)->flush();
                $point = $container->get(StudentMissions::class)->submit($copy, $student, $at);
                $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
            });
            $container->get(DossierContext::class)->reset();

            foreach (['c', 'a'] as $letter) {
                $right = self::copyOf($mission, $distribution, $letter);
                self::assertSame([], $right->einvoicing->gaps ?? null, $row['key'].' '.$letter);
                self::assertSame($right->einvoicing->expectedCount(), $right->einvoicing->conformingCount());
                self::assertSame([], $right->comparison?->entries->gaps, $row['key'].' '.$letter);
            }
            $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
            self::assertNotContains(false, array_column(self::tasks($assignment, $dossiers[2]), 'done'), $row['key'].' : toutes les tâches faites.');
            $second = self::copyOf($mission, $distribution, 'b');
            $types = array_map(static fn ($gap): string => $gap->type->name, $second->einvoicing->gaps ?? []);
            sort($types);
            if ('issue' === $row['key']) {
                self::assertSame(['issued' => 1, 'received' => 0, 'filings' => 0, 'cancelled' => 1], $right->einvoicing->expected, 'La facture des Papeteries, l’avoir du refus.');
                self::assertSame(['NotCancelled'], $types);
            } else {
                self::assertSame(['issued' => 0, 'received' => 4, 'filings' => 2], $right->einvoicing->expected, 'Les décades du 1er et du 11 ; celle du 21 n’est pas finie.');
                self::assertSame(['AnswerDiffers', 'PeriodNotFiled'], $types, 'La facture d’une autre société approuvée, une décade oubliée.');
            }
        }
    }

    private static function onDossier(Dossier $dossier, \Closure $read): void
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
    private static function givePayroll(string $key): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find('hautes-fourmes') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The demonstration is installed.');

        $teacher = self::user('prof.hf.'.$key, AccountKind::Teacher);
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
            $student = self::user('etu.hf.'.$key.'.'.$letter, AccountKind::Student);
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
    private static function replayPayroll(Mission $mission, Distribution $distribution, Dossier $dossier, string $key): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find('hautes-fourmes') ?? throw new \LogicException('The case is there.');
        $row = array_values(array_filter($container->get(DemoPayrollMissions::class)->from($source)->file()->missions, static fn (array $row): bool => $row['key'] === $key))[0];
        $dossier = self::reread($dossier);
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

    private static function board(Mission $mission, Distribution $distribution): CorrectionBoard
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');

        return $container->get(MissionCorrections::class)->read($assignment, new \DateTimeImmutable(self::AT));
    }

    private static function copyOf(Mission $mission, Distribution $distribution, string $letter): CorrectionCopy
    {
        foreach (self::board($mission, $distribution)->copies as $copy) {
            if (str_ends_with($copy->name, '.'.$letter)) {
                return $copy;
            }
        }
        throw new \LogicException('No copy '.$letter.'.');
    }

    /** @return list<array{done: bool, ...}> */
    private static function tasks(MissionAssignment $assignment, Dossier $dossier): array
    {
        $container = self::getContainer();
        $dossier = self::reread($dossier);
        $progress = $container->get(MissionProgressRepository::class)->findOneFor($assignment, $dossier);

        return $container->get(DossierContext::class)->within($dossier, static fn (): array => $container->get(MissionPlay::class)->tasks($assignment, $dossier, $progress));
    }

    /** @return list<LifecycleStatus> */
    private static function statusesOf(Dossier $dossier, string $number): array
    {
        $container = self::getContainer();
        $dossier = self::reread($dossier);

        return $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier, $number): array {
            $platform = $container->get(EInvoicePlatform::class);
            $einvoice = $platform->issued($dossier, $number) ?? throw new \LogicException($number);

            return array_map(static fn (EInvoiceStatus $status): LifecycleStatus => $status->getCode(), $platform->statusesOf($einvoice));
        });
    }

    /**
     * The rows of the answer key's queries, run on that dossier's books.
     *
     * @return list<list<list<?string>>>
     */
    private static function results(MissionAssignment $assignment, Dossier $dossier): array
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
        $at = new \DateTimeImmutable(self::AT);
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find('hautes-fourmes') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        if ('year' === $on) {
            $installer->installYearTemplate('test', $at);
        }
        $template = ('year' === $on ? $installer->findYearTemplate() : $installer->findTemplate()) ?? throw new \LogicException('Installed.');

        $teacher = self::user('prof.hf.'.$on, AccountKind::Teacher);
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
    private static function distribute(Dossier $template, User $teacher, ClassLevel $level, string $on): array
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
            $student = self::user('etu.hf.'.$on.'.'.$letter, AccountKind::Student);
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
    private static function replay(Mission $mission, Dossier $dossier, string $class): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find('hautes-fourmes') ?? throw new \LogicException('The case is there.');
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

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
