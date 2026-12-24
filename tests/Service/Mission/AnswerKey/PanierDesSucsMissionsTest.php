<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use App\Entity\Dossier\Dossier;
use App\Enum\Identity\AccountKind;
use App\Enum\Identity\ClassLevel;
use App\Enum\Mission\MissionTaskCheck;
use App\Repository\Mission\MissionAnswerKeyRepository;
use App\Repository\Mission\MissionAssignmentRepository;
use App\Service\Dossier\Demo\DemoInstaller;
use App\Service\Dossier\DossierContext;
use App\Service\Dossier\Restore\RestoreRunner;
use App\Service\Dossier\Source\DossierCases;
use App\Service\Mission\AnswerKey\DemoEInvoicingMissions;
use App\Service\Mission\AnswerKey\DemoSecondYearMissions;
use App\Service\Mission\AnswerKey\DemoYearMissions;
use App\Service\Mission\Correction\SqlCorrections;
use App\Service\Mission\CurrentMission;
use App\Service\Mission\Play\StudentMissions;
use App\Service\Payroll\Payslip\PayslipBook;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The six missions of Le Panier des Sucs (step 9E.D, IDCC 2216): each given to a class of students of its own, its answer
 * replayed on a fresh copy (every point) and a play with the mistakes the case expects (points lost). The payroll is given
 * on the first template (its months before are the setup), the VAT of March too; the inventory and the electronic
 * invoicing on the year's.
 */
final class PanierDesSucsMissionsTest extends CaseMissionsTestCase
{
    protected const string CASE = 'panier-des-sucs';

    protected const string PREFIX = 'ps';

    public function testDecemberPayrollMission(): void
    {
        [$mission, $distribution, $dossiers] = self::givePayroll('december');
        self::replayPayroll($mission, $distribution, $dossiers[2], 'december');

        // The thirteen payslips of December as the year's template holds them, the eight months before them too: what the
        // setup played is that year's payroll to the cent.
        $container = self::getContainer();
        $source = $container->get(DossierCases::class)->find(self::CASE) ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installYearTemplate('test', new \DateTimeImmutable(self::AT));
        $year = $installer->findYearTemplate() ?? throw new \LogicException('Installed.');
        foreach (['2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01', '2026-12-01'] as $month) {
            $expected = [];
            self::onDossier($year, static function (Dossier $dossier, PayslipBook $book) use ($month, &$expected): void {
                $expected = self::payslipsOfMonth($book, $dossier, $month);
            });
            self::assertNotSame([], $expected, $month);
            self::onDossier($dossiers[2], static function (Dossier $dossier, PayslipBook $book) use ($month, &$expected): void {
                self::assertSame($expected, self::payslipsOfMonth($book, $dossier, $month), $month);
            });
        }
        self::onDossier($dossiers[2], static function (Dossier $dossier, PayslipBook $book): void {
            // The case's missions.md: P08's sixteen complementary hours and her bonus, P10's twelfth, the director's none.
            self::assertSame(['3652.94', '2852.98', '3227.89', '2501.16'], self::grossAndNet($book, $dossier, '2026-12-01', ['P08', 'P10']));
        });

        foreach (['c' => 'Le corrigé rejoué sur une copie neuve.', 'a' => 'Le premier jeu est juste.'] as $letter => $why) {
            $copy = self::copyOf($mission, $distribution, $letter);
            self::assertTrue($copy->comparison?->submitted);
            self::assertSame([], $copy->comparison->entries->gaps, $why);
            self::assertSame([], $copy->comparison->entries->extraEntries());
            self::assertSame(1, $copy->comparison->entries->conformingCount());
        }
        // P10's days of unpaid leave not typed, P08's hours all at 10 %.
        self::assertSame(0, self::copyOf($mission, $distribution, 'b')->comparison?->entries->conformingCount());
    }

    public function testSickLeaveAndLevelMission(): void
    {
        [$mission, $distribution, $dossiers] = self::givePayroll('sickness');
        self::replayPayroll($mission, $distribution, $dossiers[2], 'sickness');
        self::onDossier($dossiers[2], static function (Dossier $dossier, PayslipBook $book): void {
            // P06's April: seven days of waiting period, eleven days at the net kept (missions.md).
            self::assertSame(['1048.94', '785.33'], self::grossAndNet($book, $dossier, '2026-04-01', ['P06']));
        });

        foreach (['c', 'a'] as $letter) {
            $copy = self::copyOf($mission, $distribution, $letter);
            self::assertSame([], $copy->comparison?->entries->gaps, $letter);
            self::assertSame([], $copy->payroll->gaps ?? null, $letter);
            self::assertSame(1, $copy->payroll->expectedCount ?? null);
            self::assertSame([], $copy->social->gaps ?? null, $letter);
            self::assertSame(1, $copy->social->expectedEvents ?? null);
        }
        // Every daily allowance deducted, no report, the level left at 2 A.
        $faulty = self::copyOf($mission, $distribution, 'b');
        self::assertSame(0, $faulty->comparison?->entries->conformingCount());
        self::assertCount(1, $faulty->payroll->gaps ?? []);
        self::assertCount(1, $faulty->social->gaps ?? []);
    }

    public function testVatMission(): void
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
        // March's return (INSTALLATION.md): 13 494,53 deductible, 3 274,73 to pay, on the euro.
        self::assertSame([0, 327400], $entries['TVA-2026-03']['c445510']);
        self::assertSame([0, 1349453], $entries['TVA-2026-03']['c445660']);

        self::replay($mission, $dossiers[2], DemoYearMissions::class);
        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertTrue($fresh->comparison?->submitted);
        self::assertSame([], $fresh->comparison->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame($fresh->comparison->entries->expectedCount, $fresh->comparison->entries->conformingCount());

        // The discount as other income, its VAT not taken back: the credit note and the liquidation differ.
        $faulty = self::copyOf($mission, $distribution, 'a');
        self::assertSame($faulty->comparison?->entries->expectedCount - 2, $faulty->comparison?->entries->conformingCount());
        self::assertFalse(self::copyOf($mission, $distribution, 'b')->comparison?->submitted);
    }

    public function testInventoryMission(): void
    {
        [$mission, $distribution, $dossiers] = self::give(DemoSecondYearMissions::class, 'year', ClassLevel::Second);
        $assignment = self::getContainer()->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        self::replay($mission, $dossiers[2], DemoSecondYearMissions::class);
        // The mark-up rate after the year-end discount (missions.md): 27,23 %.
        self::assertSame([['27.23']], self::results($assignment, $dossiers[2])[0]);

        $assignment = self::getContainer()->get(MissionAssignmentRepository::class)->findOneFor($mission, $distribution) ?? throw new \LogicException('Given.');
        $sql = self::getContainer()->get(SqlCorrections::class);
        self::assertSame(0, $sql->missesOf($assignment, self::reread($dossiers[2])));
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[0])), 'La variation de stock hors de la requête : les achats pris pour le coût des ventes.');
        self::assertSame(1, $sql->missesOf($assignment, self::reread($dossiers[1])), 'Aucune requête jointe.');

        $fresh = self::copyOf($mission, $distribution, 'c');
        self::assertSame([], $fresh->comparison?->entries->gaps);
        self::assertSame([], $fresh->comparison->entries->extraEntries());
        self::assertSame(2, $fresh->comparison->entries->conformingCount());
        self::assertSame(1, self::copyOf($mission, $distribution, 'a')->comparison?->entries->conformingCount(), 'La remise oubliée.');
        self::assertFalse(self::copyOf($mission, $distribution, 'b')->comparison?->submitted);
    }

    public function testElectronicInvoicingMissions(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $at = new \DateTimeImmutable(self::AT);
        $container->get(RegulatorySync::class)->run($at);
        $source = $container->get(DossierCases::class)->find(self::CASE) ?? throw new \LogicException('The case is there.');
        $installer = $container->get(DemoInstaller::class)->from($source);
        $installer->installTemplate('test', $at);
        $installer->installYearTemplate('test', $at);
        $template = $installer->findYearTemplate() ?? throw new \LogicException('Installed.');
        $teacher = self::user('prof.ps.einv', AccountKind::Teacher);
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
                self::assertSame(['issued' => 1, 'received' => 0, 'filings' => 0, 'cancelled' => 1], $right->einvoicing->expected, 'La facture du Bistrot, l’avoir du refus.');
                self::assertSame(['NotCancelled'], $types);
            } else {
                self::assertSame(['issued' => 0, 'received' => 4, 'filings' => 2], $right->einvoicing->expected, 'Les décades du 1er et du 11 ; celle du 21 n’est pas finie.');
                self::assertSame(['AnswerDiffers', 'PeriodNotFiled'], $types, 'La facture d’une autre société approuvée, une décade oubliée.');
            }
        }
    }

    /**
     * Gross and net to pay of every validated payslip of a month, by number.
     *
     * @return array<string, list<string>>
     */
    private static function payslipsOfMonth(PayslipBook $book, Dossier $dossier, string $month): array
    {
        $found = [];
        foreach ($book->payslipsOf($dossier, new \DateTimeImmutable($month)) as $payslip) {
            $snapshot = PayslipSnapshot::fromArray($payslip->getFrozen() ?? []);
            $found[$payslip->getEmployee()->getRegistrationNumber()] = [(string) $snapshot->gross->toDecimal(), (string) $snapshot->totals->netPay->toDecimal()];
        }
        ksort($found);

        return $found;
    }
}
