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
use App\Enum\EInvoicing\EReportingKind;
use App\Enum\EInvoicing\LifecycleStatus;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Identity\EntryBasis;
use App\Enum\Mission\MissionTaskCheck;
use App\Enum\Mission\PositioningLevel;
use App\Repository\Dossier\DossierRepository;
use App\Repository\EInvoicing\EInvoiceStatusRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierCases;
use App\Service\EInvoicing\EReporting\EReportingFilings;
use App\Service\EInvoicing\Platform\EInvoicePlatform;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Mission\AnswerKey\DemoEInvoicingMissions;
use App\Service\Mission\AnswerKey\DemoSecondYearMissions;
use App\Service\Mission\AnswerKey\DemoYearMissions;
use App\Service\Mission\Correction\CorrectionCopy;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Regulatory\RegulatorySync;
use App\Service\Shared\Money;
use App\Service\SqlLab\SqlDatabaseFile;
use App\Service\SqlLab\SqlQueries;
use App\Service\Tax\Vat\VatReturns;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The year's and second-year missions of the case `fixtures/cases/alveole/` (step 9C.9), each given to a distribution of the
 * template it names to three students: the answer key played in a copy and recorded, the first student's play (handed in, with
 * the mistakes the case expects), the second's (under way), and the answer replayed in the third's untouched copy, which the
 * correction finds without a gap. M3, March's three invoices: 3 800,00 to Geneva and 5 800,00 to Turin without French VAT
 * (E2 9 600,00, the DES 5 800,00), 4 200,00 on a building in Villeurbanne with VAT waiting for its receipt. M4, the services
 * in progress at 59 780,00 and the full hourly cost of production, 60,64 (the case's missions.md).
 */
final class AlveoleYearMissionsTest extends KernelTestCase
{
    private const string AT = '2026-12-07 09:00';

    public function testForeignServicesMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoYearMissions::class, 'first', ClassLevel::First);
        $container = self::getContainer();
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key, 'Le corrigé est enregistré.');
        $entries = [];
        foreach ($key->getEntries() as $entry) {
            foreach ($entry['lines'] as $line) {
                $entries[$entry['document']]['c'.$line['account']] = [$line['debit'], $line['credit']];
            }
        }
        ksort($entries);
        self::assertSame(['FV-2026-0058', 'FV-2026-0059', 'FV-2026-0060', 'TVA-2026-03'], array_keys($entries), 'Les trois factures et la liquidation.');
        self::assertSame([0, 380000], $entries['FV-2026-0058']['c706100']);
        self::assertSame([0, 580000], $entries['FV-2026-0059']['c706400']);
        self::assertSame([[0, 420000], [0, 84000]], [$entries['FV-2026-0060']['c706100'], $entries['FV-2026-0060']['c445800']]);
        self::assertArrayNotHasKey('c445800', $entries['FV-2026-0058']);
        self::assertSame([[2172500, 0], [0, 1277176], [0, 895300]], [$entries['TVA-2026-03']['c445710'], $entries['TVA-2026-03']['c445660'], $entries['TVA-2026-03']['c445510']]);

        self::replay($mission, $dossiers[2], DemoYearMissions::class);
        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertTrue($fresh->comparison?->submitted);
        self::assertSame([], $fresh->comparison->entries->gaps, 'Le corrigé rejoué sur une copie neuve ne laisse aucun écart.');
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame([4, 4], [$fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount()]);
        self::assertSame(PositioningLevel::Mastered, $fresh->proposalFor('A3.2'));

        // The DES and line E2, read on the replayed copy.
        $copy = self::reread($dossiers[2]);
        $declarations = $container->get(DossierContext::class)->within($copy, static fn (): array => $container->get(VatReturns::class)->servicesDeclaration($copy));
        $march = array_values(array_filter($declarations, static fn ($month): bool => '2026-03' === $month->month->format('Y-m')));
        self::assertCount(1, $march);
        self::assertSame(580000, $march[0]->total);
        self::assertSame(['IT99900000017'], array_column($march[0]->rows, 'vatNumber'));

        // French VAT charged to Turin for the caisson, none on the building's study: two entries differ, and the liquidation
        // reads the VAT collected on an invoice not yet paid.
        $done = self::copyOf($mission, $distribution, 'a');
        self::assertTrue($done->comparison?->submitted);
        self::assertSame([4, 1], [$done->comparison->entries->expectedCount, $done->comparison->entries->conformingCount()]);
        self::assertNotSame(PositioningLevel::Mastered, $done->proposalFor('A3.2'));

        $under = self::copyOf($mission, $distribution, 'b');
        self::assertFalse($under->comparison?->submitted);
        self::assertSame(1, $under->comparison->entries->conformingCount());
    }

    public function testWorkInProgressMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoSecondYearMissions::class, 'year', ClassLevel::Second);
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key);
        $inProgress = [];
        foreach ($key->getEntries() as $entry) {
            foreach ($entry['lines'] as $line) {
                if ('345000' === $line['account']) {
                    $inProgress[] = [$line['debit'], $line['credit']];
                }
            }
        }
        sort($inProgress);
        self::assertSame([[0, 5278000], [5978000, 0]], $inProgress, 'L’ancien en-cours annulé, le nouveau constaté.');

        // The answer key's query on a student's books: the full hourly cost of production.
        $expected = self::results($assignment, $dossiers[1]);
        self::assertSame([['60.64']], $expected[0]);

        self::replay($mission, $dossiers[2], DemoSecondYearMissions::class);
        $sql = $container->get(SqlCorrections::class);
        self::assertSame(0, $sql->missesOf($assignment, self::reread($dossiers[2])), 'Le corrigé rejoué sur une copie neuve.');
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[0])), 'La part de 2027 laissée dans les logiciels.');
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[1])), 'La requête du coût manque.');

        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertSame([], $fresh->comparison?->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame($fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount());
        $done = self::copyOf($mission, $distribution, 'a');
        self::assertTrue($done->comparison?->submitted);
        self::assertSame($fresh->comparison->entries->expectedCount - 1, $done->comparison->entries->conformingCount(), 'Les en-cours au prix de vente.');
        $under = self::copyOf($mission, $distribution, 'b');
        self::assertFalse($under->comparison?->submitted);
        self::assertNotSame([], $under->gaps);

        $this->assertTheEInvoicingMissions($distribution);
    }

    /**
     * The two e-invoicing missions (step 9C.9b) on the year template: 0227 and 0236 to deposit, 0238 to cancel, the
     * hospital's suspended 0228 to complete, six receipts (48 285,00 €, three net of a retention) to declare; four
     * invoices received and December's two finished decades to transmit, the decade of the 21st and the payments waiting.
     */
    private function assertTheEInvoicingMissions(Distribution $costs): void
    {
        $container = self::getContainer();
        $template = $costs->getTemplate() ?? throw new \LogicException('The year template.');
        $teacher = $costs->getAuthor() ?? throw new \LogicException('Its author.');
        $source = $container->get(DossierCases::class)->find('alveole') ?? throw new \LogicException('The case is there.');
        $missions = $container->get(DemoEInvoicingMissions::class)->from($source);
        $file = $missions->file();
        self::assertSame(DemoEInvoicingMissions::KEYS, array_column($file->missions, 'key'));
        self::assertSame([ClassLevel::Second, ClassLevel::Second], array_column($file->missions, 'classLevel'));
        $at = new \DateTimeImmutable(self::AT);

        foreach ($file->missions as $row) {
            [$distribution, $dossiers] = self::distribute($template, $teacher, ClassLevel::Second, $row['key']);
            $mission = $missions->give($distribution, $row['key'], true, $at) ?? throw new \LogicException('Given.');
            self::assertNull($missions->give($distribution, $row['key'], true, $at), 'Given once.');

            $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
            self::assertNotContains(true, array_column(self::tasks($assignment, $dossiers[2]), 'done'), $row['key'].' : aucune tâche faite à l’ouverture.');

            // The answer, gesture by gesture, in the untouched copy: the platform itself answers for the customers.
            $copy = self::reread($dossiers[2]);
            $student = $copy->getOwner() ?? throw new \LogicException('A student’s copy.');
            $container->get(CurrentMission::class)->reset();
            $container->get(DossierContext::class)->within($copy, function () use ($container, $missions, $copy, $student, $mission, $row, $file, $at): void {
                $missions->gestures($copy, array_values(array_diff($row['answer'], ['customer_answers'])), $student, $at, $mission, $file->invoice);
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

            $fresh = self::copyOf($mission, $distribution, 'c');
            self::assertSame([], $fresh->einvoicing->gaps ?? null, $row['key'].' : le corrigé rejoué sur une copie neuve.');
            self::assertSame($fresh->einvoicing->expectedCount(), $fresh->einvoicing->conformingCount());
            self::assertSame([], $fresh->comparison?->entries->gaps, $row['key']);
            self::assertSame([], $fresh->comparison->entries->extraEntries(), $row['key']);
            $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
            self::assertNotContains(false, array_column(self::tasks($assignment, $dossiers[2]), 'done'), $row['key'].' : toutes les tâches faites.');
            self::assertSame([], self::copyOf($mission, $distribution, 'a')->einvoicing?->gaps, $row['key'].' : le premier jeu est juste.');
            $second = self::copyOf($mission, $distribution, 'b');
            $types = array_map(static fn ($gap): string => $gap->type->name, $second->einvoicing->gaps ?? []);
            sort($types);

            if ('issue' === $row['key']) {
                self::assertSame(['issued' => 2, 'received' => 0, 'filings' => 0, 'cancelled' => 1, 'completed' => 1, 'collected' => 6], $fresh->einvoicing->expected, 'La situation du syndicat et celle de la Foncière.');
                // The second forgets the Foncière's invoice, the credit note of the one refused and the 209 of the hospital's.
                self::assertSame(['NotCancelled', 'NotCompleted', 'NotDeposited'], $types);
                self::assertSame(1, $second->comparison?->entries->expectedCount - $second->comparison->entries->conformingCount());
                self::assertSame(1, $fresh->comparison->entries->expectedCount);
                $receipts = self::declaredOn($dossiers[2], '2026-12-31');
                sort($receipts);
                self::assertSame([300000, 360000, 720000, 855000, 997500, 1596000], $receipts);
                $codes = self::statusesOf($dossiers[2], 'FV-2026-0228');
                self::assertContains(LifecycleStatus::Completed, $codes);
                // The hospital still waits for its pieces in the second's copy; its receipts are declared.
                self::assertNotContains(LifecycleStatus::Completed, self::statusesOf($dossiers[1], 'FV-2026-0228'));
                self::assertCount(6, self::declaredOn($dossiers[1], '2026-12-31'));
                $done = array_column(self::tasks($assignment, $dossiers[1]), 'done');
                self::assertSame([false, false, false, true], $done);
            } else {
                self::assertSame(['issued' => 0, 'received' => 4, 'filings' => 2], $fresh->einvoicing->expected);
                self::assertSame(['AnswerDiffers', 'PeriodNotFiled'], $types, 'La facture d’une autre société approuvée, une décade oubliée.');
                $dossier = self::reread($dossiers[2]);
                $waiting = $container->get(DossierContext::class)->within($dossier, static function () use ($container, $dossier): array {
                    $calendar = [];
                    foreach (EReportingKind::cases() as $kind) {
                        foreach ($container->get(EReportingFilings::class)->calendar($dossier, $kind) as $line) {
                            $calendar[$kind->value.' '.$line['period']->start->format('m-d')] = null !== $line['deposited'];
                        }
                    }

                    return $calendar;
                });
                self::assertTrue($waiting['transactions 12-01']);
                self::assertTrue($waiting['transactions 12-11']);
                self::assertFalse($waiting['transactions 12-21'] ?? false, 'La décade n’est pas finie.');
                self::assertFalse($waiting['payments 12-01'] ?? false, 'Décembre n’est pas fini.');
            }
        }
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
     * The collections (212) a dossier declared on that day or after: the student's own, not the template's.
     *
     * @return list<int> cents
     */
    private static function declaredOn(Dossier $dossier, string $from): array
    {
        $container = self::getContainer();
        $dossier = self::reread($dossier);
        /** @var list<EInvoiceStatus> $statuses */
        $statuses = $container->get(DossierContext::class)->within($dossier, static fn (): array => $container->get(EInvoiceStatusRepository::class)->findBy([]));
        $declared = [];
        foreach ($statuses as $status) {
            if (LifecycleStatus::Collected === $status->getCode() && $status->getPostedOn()->format('Y-m-d') >= $from) {
                $declared[] = Money::sum(EInvoicePlatform::collectedByRate([$status]))->cents;
            }
        }

        return $declared;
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
        $source = $container->get(DossierCases::class)->find('alveole') ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        if ('year' === $on) {
            $installer->installYearTemplate('test', $at);
        }
        $template = ('year' === $on ? $installer->findYearTemplate() : $installer->findTemplate()) ?? throw new \LogicException('Installed.');

        $teacher = self::user('prof.annee.'.$on, AccountKind::Teacher);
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

    /**
     * The mission's answer made by the fresh copy's student: its gestures, or its queries saved and joined; handed in.
     *
     * @param class-string<DemoYearMissions|DemoSecondYearMissions> $class
     */
    private static function replay(Mission $mission, Dossier $dossier, string $class): void
    {
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find('alveole') ?? throw new \LogicException('The case is there.');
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

    private static function copyOf(Mission $mission, Distribution $distribution, string $letter): CorrectionCopy
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        foreach ($container->get(MissionCorrections::class)->read($assignment, new \DateTimeImmutable(self::AT))->copies as $copy) {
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
