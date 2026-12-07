<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The format of the payroll missions (step 9A.14): the demonstration's file and the minimal mission of the tests read
 * whole; a file of the wrong shape refused with the key at fault.
 */
final class DemoPayrollMissionFileTest extends TestCase
{
    private const string MISSION = <<<'YAML'
        missions:
          - title: Paie
            date: '2026-04-30'
            due_days: 7
            level: warnings
            behaviour: %behaviour%
            modules: [payroll]
            tasks:
              - {key: paie, title: Paie, instruction: Paie, check: declared}
            answer:
              - %gesture%
            plays:
              - {rank: 0, gestures: [], declare: [%declare%], submit: true}
        YAML;

    private const string MONTH = "payroll_month: {month: '2026-04', elements: {S002: {rate: {'1010': '10'}}}}";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/peyra-payroll-missions-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testTheDemonstrationsFileAndTheMinimalMissionAreRead(): void
    {
        $root = \dirname(__DIR__, 4);
        self::assertSame([], DemoPayrollMissionFile::read($root.'/fixtures/demo/payroll_missions.yaml')->missions, 'M4-A et M4-B viennent à l’étape 9A.15.');

        $missions = DemoPayrollMissionFile::read($root.'/tests/Fixtures/Payroll/payroll_missions_minimal.yaml')->missions;
        self::assertCount(1, $missions);
        $mission = $missions[0];
        self::assertSame('2026-04-30', $mission['date']->format('Y-m-d'));
        self::assertSame(['hire', 'exit', 'payroll_month'], array_column($mission['answer'], 'kind'));
        [$hire, $exit, $month] = $mission['answer'];
        self::assertSame('hire', $hire['kind']);
        self::assertCount(1, $hire['drafts']);
        self::assertSame(['S012', 'TAM-N6E1', '2 mois', 250_000], [$hire['drafts'][0]->registrationNumber, $hire['drafts'][0]->agreementLevel, $hire['drafts'][0]->trialPeriod, $hire['drafts'][0]->baseSalary]);
        self::assertSame('exit', $exit['kind']);
        self::assertSame(['S010', 'resignation', '2026-03-31', '2026-04-30'], [$exit['number'], $exit['draft']->reason, $exit['draft']->notifiedOn, $exit['draft']->exitOn]);
        self::assertSame('payroll_month', $month['kind']);
        self::assertSame('2026-04-01', $month['month']->format('Y-m-d'));
        self::assertSame(['rate.1010' => '3', 'quantity.3000' => '16'], $month['typed']['S003']);
        self::assertSame(['S004' => ['2010']], $month['removed']);
        self::assertTrue($month['post']);
        self::assertSame(['hire', 'exit', 'payroll_month'], array_column($mission['plays'][0]['gestures'], 'kind'), 'Le jeu reprend le corrigé.');
    }

    public function testTheCardsGroupsBecomeItsFields(): void
    {
        $gesture = "payroll_month: {month: '2026-10', post: false, elements: {S009: {quantity: {'1221': '21'}, amount: {'1240': '64.80'}, sick_leave: {from: '2026-10-12', to: '2026-10-21'}, unpaid_days: '1'},"
            ." S010: {compensatory_leave: {hours: '70', days_taken: '10', days_acquired: '10', reference_gross: '26000.00'}, severance: {reference_salary: '2600.00'}}}}";
        $month = $this->read($gesture)->missions[0]['answer'][0];
        self::assertSame('payroll_month', $month['kind']);
        self::assertFalse($month['post']);
        self::assertSame(['quantity.1221' => '21', 'amount.1240' => '64.80', 'sickLeave.from' => '2026-10-12', 'sickLeave.to' => '2026-10-21', 'unpaidDays' => '1'], $month['typed']['S009']);
        self::assertSame(['compensatoryLeave.hours' => '70', 'compensatoryLeave.daysTaken' => '10', 'compensatoryLeave.daysAcquired' => '10', 'compensatoryLeave.referenceGross' => '26000.00', 'severance.referenceSalary' => '2600.00'], $month['typed']['S010']);
    }

    /** @return iterable<string, array{string, string, string}> a gesture, the behaviour, then the key the refusal names */
    public static function malformed(): iterable
    {
        yield 'geste inconnu' => ['payslip: {month: 2026-04}', 'propose', 'missions[0].answer[0] : un geste parmi'];
        yield 'deux gestes dans un dictionnaire' => ['{exit: {number: S010}, hire: {number: S012}}', 'propose', 'missions[0].answer[0] : un geste parmi'];
        yield 'embauche sans conditions' => ['hire: {number: S012, contract: {type: permanent}}', 'propose', 'missions[0].answer[0].hire : un salarié avec « contract »'];
        yield 'embauche, clé inconnue' => ["hire: {number: S012, contract: {type: permanent}, terms: [{from: '2026-04-15', grade: N1, salary: '1900.00'}]}", 'propose', 'missions[0].answer[0].hire.terms[0].grade'];
        yield 'sortie sans matricule' => ["exit: {reason: resignation, exit_on: '2026-04-30'}", 'propose', 'missions[0].answer[0].exit.number'];
        yield 'sortie, clé inconnue' => ['exit: {number: S010, motive: resignation}', 'propose', 'missions[0].answer[0].exit.motive'];
        yield 'mois illisible' => ['payroll_month: {month: avril}', 'propose', 'missions[0].answer[0].payroll_month.month'];
        yield 'mois, clé inconnue' => ["payroll_month: {month: '2026-04', pay: true}", 'propose', 'missions[0].answer[0].payroll_month.pay'];
        yield 'valeur qui n’est pas un texte' => ["payroll_month: {month: '2026-04', elements: {S002: {rate: {'1010': 10}}}}", 'propose', 'payroll_month.elements.S002.rate.1010'];
        yield 'champ de carte inconnu' => ["payroll_month: {month: '2026-04', elements: {S002: {bonus: {'1010': '10'}}}}", 'propose', 'payroll_month.elements.S002.bonus'];
        yield 'partie de groupe inconnue' => ["payroll_month: {month: '2026-08', elements: {S002: {paid_leave: {days: '15'}}}}", 'propose', 'payroll_month.elements.S002.paid_leave.days'];
        yield 'écriture passée sous « Laisser saisir »' => [self::MONTH, 'let_enter', 'missions[0].answer[0].payroll_month.post'];
    }

    #[DataProvider('malformed')]
    public function testAFileOfTheWrongShapeIsRefusedWithItsKey(string $gesture, string $behaviour, string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($key);
        $this->read($gesture, $behaviour);
    }

    public function testAMissionWithoutItsDateOrWithAnUnknownTaskIsRefused(): void
    {
        $file = $this->directory.'/sans-date.yaml';
        file_put_contents($file, str_replace("    date: '2026-04-30'\n", '', self::yaml(self::MONTH, 'propose', 'paie')));
        try {
            DemoPayrollMissionFile::read($file);
            self::fail('Une mission sans date est refusée.');
        } catch (\InvalidArgumentException $refused) {
            self::assertStringContainsString('missions[0].date', $refused->getMessage());
        }

        $this->expectExceptionMessage('missions[0].plays[0].declare');
        $this->read(self::MONTH, 'propose', 'embauche');
    }

    private function read(string $gesture, string $behaviour = 'propose', string $declare = 'paie'): DemoPayrollMissionFile
    {
        $file = $this->directory.'/'.bin2hex(random_bytes(4)).'.yaml';
        file_put_contents($file, self::yaml($gesture, $behaviour, $declare));

        return DemoPayrollMissionFile::read($file);
    }

    private static function yaml(string $gesture, string $behaviour, string $declare): string
    {
        return strtr(self::MISSION, ['%gesture%' => $gesture, '%behaviour%' => $behaviour, '%declare%' => $declare]);
    }
}
