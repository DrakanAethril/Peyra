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
use App\Enum\Payroll\SocialAnomalyCode;
use App\Repository\Dossier\DossierRepository;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Mission\MissionProgressRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Dossier\Source\DossierSource;
use App\Service\Mission\AnswerKey\AnswerGestures;
use App\Service\Mission\AnswerKey\DemoPayrollMissions;
use App\Service\Mission\Correction\CorrectionCopy;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Mission\Correction\SocialFilingGap;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\MissionPlay;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Payroll\Filing\FiledContractEnd;
use App\Service\Payroll\Filing\SocialAnomaly;
use App\Service\Payroll\Filing\SocialFilings;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The four missions of the simulated DSN (lot 13, step 13.6), each given to a distribution of its company's first template
 * to three students: its answer key played in a copy and recorded with one accepted filing, in time and without an anomaly;
 * the answer replayed in the third student's untouched copy, which the correction finds without a gap and whose filing ticks
 * its task; the first two students' plays, right or with the mistake to expect.
 */
final class SocialFilingMissionsTest extends KernelTestCase
{
    /** @return iterable<string, array{?string, string, string, ?string, string, string, string}> case, key, nature, employee, the day filed, the day due, the ticked task */
    public static function missions(): iterable
    {
        yield 'Déposer la DSN d’août' => [null, 'dsn', 'monthly', null, '2026-09-10', '2026-09-15', 'dsn_filed'];
        yield 'Fin de CDD' => [null, 'fixed-term-end', 'contract_end', 'S011', '2026-10-02', '2026-10-07', 'event_reported'];
        yield 'Arrêt de travail' => ['trois-rivieres', 'sick-leave', 'sick_leave', 'T07', '2026-04-10', '2026-04-14', 'event_reported'];
        yield 'DSN de septembre rejetée' => ['alveole', 'rejected-dsn', 'monthly', null, '2026-10-09', '2026-10-15', 'dsn_filed'];
    }

    #[DataProvider('missions')]
    public function testTheAnswerComparedWithItselfHasNoGap(?string $case, string $key, string $nature, ?string $employee, string $filedOn, string $dueOn, string $check): void
    {
        [$mission, $distribution, $dossiers] = self::give($case, $key);
        $container = self::getContainer();
        $answerKey = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertSame([], $answerKey?->getEntries(), 'Aucune écriture attendue.');
        self::assertSame([], $answerKey->getSocialFilingBaseline(), 'Aucun dépôt préparé.');
        $expected = $answerKey->getSocialFilings() ?? [];
        self::assertSame([[$nature, $employee, $filedOn, $dueOn, true]], array_map(static fn (array $fact): array => [$fact['nature'], $fact['employee'], $fact['filedOn'], $fact['dueOn'], $fact['accepted']], $expected));

        $this->replayAnswer($mission, $case, $key, $dossiers[2]);
        $answer = $dossiers[2]->getId();
        $anomalies = $this->within($answer, static fn (Dossier $dossier): array => array_map(
            static fn (SocialAnomaly $anomaly): SocialAnomalyCode => $anomaly->code,
            ($container->get(SocialFilings::class)->filing($dossier, $expected[0]['number']) ?? throw new \LogicException('Filed.'))->getAnomalies(),
        ));
        self::assertSame([], $anomalies);

        $copy = self::copyOf($mission, $distribution, 'c');
        self::assertTrue($copy->comparison?->submitted);
        self::assertSame([[], [], []], [$copy->gaps, $copy->social?->gaps, $copy->social?->extra]);
        self::assertSame([1, 1], [$copy->social?->expectedCount(), $copy->social?->conformingCount()]);
        self::assertSame([], $copy->comparison->entries->gaps);
        foreach ($mission->getActivities() as $activity) {
            self::assertSame(PositioningLevel::Mastered, $copy->proposalFor($activity), $activity);
        }
        $done = $this->doneChecks($mission, $distribution, (int) $answer);
        self::assertTrue($done[$check] ?? false, 'Le dépôt de l’étudiant coche sa tâche.');
    }

    public function testTheDsnNotFiledIsMissing(): void
    {
        [$mission, $distribution] = self::give(null, 'dsn');

        self::assertSame([], self::copyOf($mission, $distribution, 'a')->social?->gaps);
        self::assertSame(['Non déposée'], self::labels(self::copyOf($mission, $distribution, 'b')));
    }

    public function testTheContractEndDeclaresSixMonthsAndTheWrongLastDayIsSeen(): void
    {
        [$mission, $distribution, $dossiers] = self::give(null, 'fixed-term-end');

        $end = $this->within($dossiers[0]->getId(), static function (Dossier $dossier): ?FiledContractEnd {
            $filing = self::getContainer()->get(SocialFilings::class)->filing($dossier, 'DSN-2026-000001');
            $event = $filing?->getEvent();

            return $event instanceof FiledContractEnd ? $event : null;
        });
        self::assertNotNull($end);
        self::assertSame('031', $end->end->code->value);
        self::assertSame(['2026-04', '2026-05', '2026-06', '2026-07', '2026-08', '2026-09'], array_map(static fn ($pay): string => $pay->month->format('Y-m'), $end->months));
        self::assertSame([], $end->missing, 'Embauché le 01/04 : tous ses mois sont dans le dossier.');
        self::assertSame([], self::copyOf($mission, $distribution, 'a')->social?->gaps);
        self::assertSame(['Dernier jour travaillé : 30/09/2026, 29/09/2026'], self::dates(self::copyOf($mission, $distribution, 'b')));
    }

    public function testTheFridayBeforeEasterIsReportedThenReplacedOrLeft(): void
    {
        [$mission, $distribution, $dossiers] = self::give('trois-rivieres', 'sick-leave');

        $codes = $this->within($dossiers[0]->getId(), static fn (Dossier $dossier): array => array_map(
            static fn ($filing): array => [$filing->isAccepted(), array_map(static fn (SocialAnomaly $anomaly): string => $anomaly->code->value, $filing->getAnomalies()), $filing->getReplacesNumber()],
            self::getContainer()->get(SocialFilings::class)->events($dossier)->filings,
        ));
        self::assertSame([[true, ['A06'], null], [true, [], 'DSN-2026-000001']], $codes);
        self::assertSame([], self::copyOf($mission, $distribution, 'a')->social?->gaps);
        self::assertSame(['Dernier jour travaillé : 06/04/2026, 03/04/2026'], self::dates(self::copyOf($mission, $distribution, 'b')));
    }

    public function testTheMissingNirIsRejectedAndBothPathsAreRight(): void
    {
        [$mission, $distribution, $dossiers] = self::give('alveole', 'rejected-dsn');

        // Prepared without her number: neither the fiche nor her payslip asked for it.
        self::assertNull($this->within($dossiers[2]->getId(), static fn (Dossier $dossier): ?string => self::getContainer()->get(EmployeeRepository::class)->findOneByNumber($dossier, 'A06')?->getNir()));
        $rejected = self::copyOf($mission, $distribution, 'a');
        self::assertSame([[], 1, PositioningLevel::Mastered], [$rejected->social?->gaps, \count($rejected->social->rejected ?? []), $rejected->proposalFor('A4.3')], 'Un rejet traité n’enlève rien.');
        $left = self::copyOf($mission, $distribution, 'b');
        self::assertSame([['Non déposée'], 1], [self::labels($left), \count($left->social->rejected ?? [])]);
        self::assertFalse($this->doneChecks($mission, $distribution, (int) $dossiers[1]->getId())['dsn_filed'] ?? true);
    }

    /** @return list<string> */
    private static function labels(CorrectionCopy $copy): array
    {
        return array_map(static fn (SocialFilingGap $gap): string => $gap->label(), $copy->social->gaps ?? []);
    }

    /** @return list<string> */
    private static function dates(CorrectionCopy $copy): array
    {
        return array_map(static fn (SocialFilingGap $gap): string => $gap->label().' : '.$gap->expected.', '.$gap->found, $copy->social->gaps ?? []);
    }

    /** @return array<string, bool> by check, whether the mission's task is done in that dossier */
    private function doneChecks(Mission $mission, Distribution $distribution, int $id): array
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');

        return $this->within($id, static function (Dossier $dossier) use ($container, $assignment, $mission): array {
            $done = [];
            foreach ($container->get(MissionPlay::class)->tasks($assignment, $dossier, $container->get(MissionProgressRepository::class)->findOneFor($assignment, $dossier)) as $rank => $task) {
                $done[$mission->getTasks()[$rank]['check']] = $task['done'];
            }

            return $done;
        });
    }

    /**
     * @template T
     *
     * @param \Closure(Dossier): T $read
     *
     * @return T
     */
    private function within(?int $id, \Closure $read): mixed
    {
        $container = self::getContainer();
        $dossier = $container->get(DossierRepository::class)->find($id) ?? throw new \LogicException('The copy is there.');
        $container->get(CurrentMission::class)->reset();
        try {
            return $container->get(DossierContext::class)->within($dossier, static fn () => $read($dossier));
        } finally {
            $container->get(DossierContext::class)->reset();
        }
    }

    private function replayAnswer(Mission $mission, ?string $case, string $key, Dossier $copy): void
    {
        $container = self::getContainer();
        $row = array_find($container->get(DemoPayrollMissions::class)->from(self::source($case))->file()->missions, static fn (array $row): bool => $row['key'] === $key) ?? throw new \LogicException('No mission '.$key.'.');
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $this->within($copy->getId(), static function (Dossier $dossier) use ($container, $row, $at): void {
            $student = $dossier->getOwner() ?? throw new \LogicException('A student’s copy.');
            $container->get(AnswerGestures::class)->play($dossier, $row['answer'], $student, $at, 'test');
            $container->get(EntityManagerInterface::class)->flush();
            $point = $container->get(StudentMissions::class)->submit($dossier, $student, $at);
            $container->get(RestoreRunner::class)->preparePoint((int) $point->getId(), $at);
        });
    }

    private static function copyOf(Mission $mission, Distribution $distribution, string $letter): CorrectionCopy
    {
        $container = self::getContainer();
        $assignment = $container->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');

        return array_find($container->get(MissionCorrections::class)->read($assignment, new \DateTimeImmutable('2026-12-07 09:00'))->copies, static fn (CorrectionCopy $copy): bool => str_ends_with($copy->name, '.'.$letter)) ?? throw new \LogicException('No copy '.$letter.'.');
    }

    private static function source(?string $case): DossierSource
    {
        $container = self::getContainer();

        return null === $case ? $container->get(DossierSource::class) : ($container->get(DossierCases::class)->find($case) ?? throw new \LogicException('The case is there.'));
    }

    /**
     * The mission of that key given, with its plays, to a distribution of the first template for three students: the third
     * played nothing.
     *
     * @return array{Mission, Distribution, list<Dossier>}
     */
    private static function give(?string $case, string $key): array
    {
        self::bootKernel();
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $at = new \DateTimeImmutable('2026-12-07 09:00');
        $container->get(RegulatorySync::class)->run($at);
        $source = self::source($case);
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $template = $installer->findTemplate() ?? throw new \LogicException('The template is installed.');
        $teacher = self::user('prof.dsn', AccountKind::Teacher);
        $entityManager->persist($teacher);
        $number = random_int(2100, 8000);
        $year = new SchoolYear(new \DateTimeImmutable($number.'-09-01'), new \DateTimeImmutable(($number + 1).'-08-31'), $at);
        $class = new SchoolClass($year, 'BTS CG 1 DSN', ClassLevel::First, $at);
        $entityManager->persist($year);
        $entityManager->persist($class);
        $distribution = new Distribution($template, $teacher, $class, DistributionMode::Individual, $template->getDossierDate(), $at);
        $entityManager->persist($distribution);
        $dossiers = [];
        foreach (['a', 'b', 'c'] as $letter) {
            $student = self::user('etu.dsn.'.$letter, AccountKind::Student);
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
        $missions = $service->give($distribution, $service->file(), true, $at, $key);
        self::assertCount(1, $missions);

        return [$missions[0], $distribution, $dossiers];
    }

    private static function user(string $login, AccountKind $kind): User
    {
        $student = AccountKind::Student === $kind;

        return new User('uid:'.$login, $login, ucfirst($login), $kind, $student ? EntryBasis::StudentGroup : EntryBasis::TeacherGroup, [$student ? 'student' : 'teacher', 'cg-1'], new \DateTimeImmutable('2026-01-01'));
    }
}
