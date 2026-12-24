<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\AnswerKey;

use App\Entity\Dossier\Dossier;
use App\Entity\Mission\Mission;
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
use App\Service\Regulatory\RegulatorySync;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The six missions of the case `fixtures/cases/hautes-fourmes/` (step 9D.C, IDCC 1979), each given to three students of the
 * template it names: the answer key recorded, the answer replayed on an untouched copy (no gap), and a student's plays with
 * the mistakes the case expects (points lost). The payroll is given on the first template (its months before are the setup),
 * the till reports' mission too; the inventory and the electronic invoicing on the year's.
 */
final class HautesFourmesMissionsTest extends CaseMissionsTestCase
{
    protected const string CASE = 'hautes-fourmes';

    protected const string PREFIX = 'hf';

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
            // H12's tenth of the season (942,12, no end-of-contract indemnity); H06's sick pay: 93,60 h at 90 % less the
            // allowances of the sixteen days kept (15 to 30/09), 16 x 42,97 = 687,52.
            self::assertSame(['3259.26', '2247.67', '1137.86', '810.99'], self::grossAndNet($book, $dossier, '2026-09-01', ['H12', 'H06']));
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
}
