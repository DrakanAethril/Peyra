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
use App\Enum\Payroll\ExitReason;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Repository\Payroll\EmployeeRepository;
use App\Service\Dossier\Copy\DossierCopier;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Mission\AnswerKey\DemoPayrollMissions;
use App\Service\Mission\Correction\CorrectionBoard;
use App\Service\Mission\Correction\MissionCorrections;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Statement\PayrollPosting;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The two payroll missions of `fixtures/demo/payroll_missions.yaml` (step 9A.15), each given to a distribution of the
 * demonstration's first template (31/03/2026, under IDCC 3222) to two students: the answer key played in a copy and
 * recorded, the first student's play (handed in) and the second's (under way). The amounts are those of the texts, worked
 * out apart from the engine:
 *
 * - M4-A, October: Mehdi Benali's 9 overtime hours at 25 % (L3121-36 : hourly rate 2 150,00 / 151,67 = 14,1755, × 1,25 =
 *   17,7194; the employee reduction is 11,31 % of 159,47, art. D241-21; the employer deduction 1,50 € an hour in a firm of
 *   fewer than 20 employees, art. D241-24); Damien Fournier's arrest from Monday 12 to Wednesday 21/10: 8 working days of
 *   7 h = 56 h absent, and IDCC 3222 art. 35 (version of 19/01/2017: three waiting days for
 *   five years of seniority, then 100 %) maintains the 5 days of the 15th to the 21st, 35 h, less the 214,90 of IJSS - the hours
 *   valued on the month's real hours, the card's default since 2026-12-08 (22 working days of 7 h, 154 h: 1 868,00 / 154 = 12,1299);
 * - M4-B, June: Élodie Masson hired on 15/06, 16 days of 30 calendar days worked: 2 500,00 × 16 / 30 = 1 333,33; her
 *   old-age contribution (plafonnée) 6,9 % of it; and Lucie Perrin's May payslip, the 12 days of leave left of 30 paid the
 *   tenth of the reference pay (29 952,00 of the twelve months before May, 2 730,00 of May): 32 682,00 × 10 % × 12 / 30
 *   (L3141-24).
 */
final class DemoPayrollMissionsM4Test extends KernelTestCase
{
    public function testOctoberMissionIsPlayedAndComparedWithoutGap(): void
    {
        [$mission, $distribution, $dossiers] = self::give('october');

        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key, 'Le corrigé est enregistré.');
        self::assertSame([], $key->getPayroll() ?? [], 'Aucun salarié ne change : le corrigé n’attend que l’écriture de paie.');
        self::assertCount(1, $key->getEntries(), 'Seule la paie d’octobre est attendue : les mois d’avant sont l’état de départ.');

        $context->within($dossiers[0], function () use ($dossiers, $container): void {
            $book = $container->get(PayslipBook::class);
            self::assertSame('2026-11-01', $book->month($dossiers[0])->format('Y-m-d'), 'Octobre est clos.');
            $rows = self::rows($book, $dossiers[0], '2026-10-01');
            // Benali: 9 h × 17,7194 = 159,47 ; réduction salariale 11,31 % de 159,47 = 18,04 ; déduction patronale 9 h × 1,50.
            self::assertSame([15947, -1804, -1350], [$rows['S008'][1100]['employeeAmount'], $rows['S008'][2910]['employeeAmount'], $rows['S008'][2920]['employerAmount']]);
            self::assertSame('17.7194', $rows['S008'][1100]['employeeRate']);
            // Fournier, on October's real hours: 56 h × 12,1299 = 679,27 out; 35 h × 12,1299 = 424,55 less 214,90 of IJSS = 209,65 maintained.
            self::assertSame([-67927, 20965], [$rows['S009'][1210]['employeeAmount'], $rows['S009'][1221]['employeeAmount']]);
            self::assertSame('35', $rows['S009'][1221]['base']);
            self::assertArrayNotHasKey('S011', $rows, 'Yanis Chabert, dont le contrat a pris fin le 30/09, n’est plus payé : dix bulletins.');
            self::assertCount(10, $rows);
            // His last payslip, in the starting state: a tenth of the 11 700,00 of the contract, not of September alone
            // (step 12.3: 195,00 before), then the tenth of 12 870,00 for the leave - revue_12_3.py.
            $september = self::rows($book, $dossiers[0], '2026-09-01');
            self::assertSame([117000, 128700], [$september['S011'][1500]['employeeAmount'], $september['S011'][1320]['employeeAmount']]);
            // The gross of Fournier: 1 868,00 + 74,72 (4 %) − 679,27 + 209,65 = 1 473,10, the base of his contributions.
            self::assertSame('1473.10', $rows['S009'][2200]['base']);
            self::assertCount(1, $container->get(PayrollPosting::class)->standing($dossiers[0], 'PAIE-2026-10'));
        });
        $context->reset();

        $board = self::board($mission, $distribution);
        [$done, $under] = self::copiesOf($board);
        self::assertTrue($done->comparison?->submitted);
        self::assertSame([], $done->comparison->entries->gaps, 'Le corrigé rejoué sur une copie neuve ne laisse aucun écart d’écriture.');
        self::assertSame([], $done->comparison->entries->extraEntries());
        self::assertSame(1, $done->comparison->entries->expectedCount);
        self::assertSame(1, $done->comparison->entries->conformingCount());
        // Review 9A.R1: the five invoices of April the template leaves « à traiter » (lot 2's mission) are no work of this
        // one - their slipped errors are neither gaps nor errors to find, and the copy handed in is proposed Maîtrisé.
        self::assertSame([], $done->gaps);
        self::assertSame(0, $done->comparison->pieces->toFind());
        self::assertSame(PositioningLevel::Mastered, $done->proposalFor('A4.2'));
        // The student under way closed the month and did not pass its entry, nor hand in.
        self::assertFalse($under->comparison?->submitted);
        self::assertSame(0, $under->comparison->entries->conformingCount());
    }

    public function testHireMissionIsPlayedAndComparedWithoutGap(): void
    {
        [$mission, $distribution, $dossiers] = self::give('hire');

        $container = self::getContainer();
        $context = $container->get(DossierContext::class);
        $key = $container->get(MissionAnswerKeyRepository::class)->findOneBy(['mission' => $mission]);
        self::assertNotNull($key);
        self::assertSame(['S012'], array_column($key->getPayroll() ?? [], 'number'), 'Le corrigé attend l’embauche : la sortie de Lucie Perrin est de l’état de départ.');

        $context->within($dossiers[0], function () use ($dossiers, $container): void {
            self::assertSame('2026-06-30', $dossiers[0]->getDossierDate()->format('Y-m-d'));
            $employees = $container->get(EmployeeRepository::class);
            $masson = $employees->findOneByNumber($dossiers[0], 'S012') ?? throw new \LogicException('Élodie Masson is hired.');
            self::assertSame('TAM-N6E1', $masson->termsAt(new \DateTimeImmutable('2026-06-30'))->getAgreementLevel());
            self::assertSame('2 mois', $masson->getTrialPeriod());
            self::assertSame(ExitReason::Resignation, ($employees->findOneByNumber($dossiers[0], 'S010') ?? throw new \LogicException('Lucie Perrin is there.'))->getExitReason());
            $book = $container->get(PayslipBook::class);
            self::assertSame('2026-07-01', $book->month($dossiers[0])->format('Y-m-d'), 'Juin est clos.');
            $june = self::rows($book, $dossiers[0], '2026-06-01');
            self::assertCount(11, $june, 'Dix salariés présents moins Lucie Perrin, plus Yanis Chabert et Élodie Masson.');
            // 14 days of 30 not worked: 2 500,00 × 14 / 30 = 1 166,67 out, 1 333,33 left; the plafonded old-age 6,9 % of it = 92,00.
            self::assertSame([-116667, '14', '1333.33', 9200], [$june['S012'][1230]['employeeAmount'], $june['S012'][1230]['base'], $june['S012'][2200]['base'], $june['S012'][2200]['employeeAmount']]);
            self::assertSame('3.8', $june['S012'][4200]['employeeRate']);
            // Lucie Perrin's May: (29 952,00 + 2 600,00 + 130,00) × 10 % × 12 / 30 = 1 307,28 on a base of 13 072,80.
            $may = self::rows($book, $dossiers[0], '2026-05-01');
            self::assertSame(['13072.80', 130728], [$may['S010'][1320]['base'], $may['S010'][1320]['employeeAmount']]);
            // The reference 29 952,00 is what the statement's months paid: 16 302,00 of June to November 2025, then five months at 2 730,00.
            $paid = 0;
            foreach (['2025-12-01', '2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01'] as $month) {
                foreach ($book->payslipsOf($dossiers[0], new \DateTimeImmutable($month)) as $payslip) {
                    if ('S010' === $payslip->getEmployee()->getRegistrationNumber()) {
                        $paid += PayslipSnapshot::fromArray($payslip->getFrozen() ?? [])->gross->cents;
                    }
                }
            }
            self::assertSame(1365000, $paid);
            self::assertCount(1, $container->get(PayrollPosting::class)->standing($dossiers[0], 'PAIE-2026-06'));
        });
        $context->reset();

        [$done, $under] = self::copiesOf(self::board($mission, $distribution));
        self::assertTrue($done->comparison?->submitted);
        self::assertSame([], $done->comparison->entries->gaps);
        self::assertSame([], $done->comparison->entries->extraEntries());
        self::assertGreaterThan(0, $done->comparison->entries->expectedCount);
        self::assertSame($done->comparison->entries->expectedCount, $done->comparison->entries->conformingCount());
        self::assertNotNull($done->payroll);
        self::assertSame([2, 2], [$done->payroll->expectedCount, $done->payroll->conformingCount], 'Le niveau et l’essai d’Élodie Masson.');
        self::assertSame([], $done->payroll->gaps);
        // Review 9A.R1: the hiring weighs on the activities of P4 with the entry - all right, Maîtrisé.
        self::assertSame(PositioningLevel::Mastered, $done->proposalFor('A4.1'));
        // The student under way hired her and did not close June: the entry is missing, the hiring is right.
        self::assertFalse($under->comparison?->submitted);
        self::assertSame([2, 2], [$under->payroll?->expectedCount, $under->payroll?->conformingCount]);
        self::assertSame(0, $under->comparison->entries->conformingCount());
    }

    /**
     * The mission of that key given, with its plays, to a distribution of the template for two students.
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
        $installer = $container->get(DemoInstaller::class);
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
        foreach (['a', 'b'] as $letter) {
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

        $service = $container->get(DemoPayrollMissions::class);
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
     * The two copies, the student who handed in first.
     *
     * @return array{\App\Service\Mission\Correction\CorrectionCopy, \App\Service\Mission\Correction\CorrectionCopy}
     */
    private static function copiesOf(CorrectionBoard $board): array
    {
        self::assertCount(2, $board->copies);
        $copies = $board->copies;
        usort($copies, static fn ($a, $b): int => (int) ($b->comparison->submitted ?? false) <=> (int) ($a->comparison->submitted ?? false));

        return [$copies[0], $copies[1]];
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
