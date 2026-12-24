<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Enum\Identity\ClassLevel;
use App\Service\Dossier\Demo\DemoPayrollMissionFile;
use App\Service\Payroll\Engine\PayslipForcing;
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
        $shipped = DemoPayrollMissionFile::read($root.'/fixtures/demo/payroll_missions.yaml')->missions;
        self::assertSame(['october', 'hire', 'dsn', 'fixed-term-end'], array_column($shipped, 'key'), 'M4-A et M4-B (étape 9A.15), les deux de la DSN (13.6), une distribution chacune.');
        self::assertSame(['2026-10-31', '2026-06-30', '2026-09-10', '2026-10-02'], array_map(static fn (array $mission): string => $mission['date']->format('Y-m-d'), $shipped));
        // M4-A: the conditions of May, June and September (the minima of 3222, the SMIC and the apprentice's share of it,
        // review 9A.R1), the six months before it (Yanis Chabert's exit among them), then October alone as the answer.
        self::assertSame(['terms', 'terms', 'terms', 'terms', 'terms', 'terms', 'terms', 'terms', 'payroll_month', 'payroll_month', 'payroll_month', 'payroll_month', 'payroll_month', 'exit', 'payroll_month'], array_column($shipped[0]['setup'], 'kind'));
        // M4-B: the conditions of May and June, April, Lucie Perrin's exit and May.
        self::assertSame(['terms', 'terms', 'terms', 'terms', 'terms', 'payroll_month', 'exit', 'payroll_month'], array_column($shipped[1]['setup'], 'kind'));
        self::assertSame(['payroll_month'], array_column($shipped[0]['answer'], 'kind'));
        self::assertSame(['S009'], $shipped[0]['answer'][0]['propose'], 'Le maintien de Damien Fournier est proposé.');
        self::assertSame(['hire', 'payroll_month'], array_column($shipped[1]['answer'], 'kind'));
        // The DSN of August: October's months before, without the exit of September; Yanis Chabert's end: October's own setup.
        self::assertSame([...array_fill(0, 8, 'terms'), ...array_fill(0, 5, 'payroll_month')], array_column($shipped[2]['setup'], 'kind'));
        self::assertEquals($shipped[0]['setup'], $shipped[3]['setup']);
        self::assertSame(['dsn', 'event'], array_map(static fn (array $mission): string => $mission['answer'][0]['kind'], [$shipped[2], $shipped[3]]));
        self::assertSame([0, 1], array_column($shipped[0]['plays'], 'rank'));
        self::assertSame([true, false], array_column($shipped[0]['plays'], 'submit'));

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

    public function testTheCasesFileIsRead(): void
    {
        $shipped = DemoPayrollMissionFile::read(\dirname(__DIR__, 4).'/fixtures/cases/trois-rivieres/payroll_missions.yaml')->missions;
        self::assertSame(['april', 'retirement', 'sick-leave'], array_column($shipped, 'key'), 'M1 et M2 (étape 9B.8), M3 (13.6).');
        self::assertSame(['2026-04-30', '2026-09-30', '2026-04-10'], array_map(static fn (array $mission): string => $mission['date']->format('Y-m-d'), $shipped));
        self::assertSame([ClassLevel::First, ClassLevel::Second, ClassLevel::First], array_column($shipped, 'classLevel'), 'M1 et M3 en 1re année, M2 en 2e.');
        self::assertSame([[], ['payroll_month', 'payroll_month', 'terms', 'terms', 'exit', 'payroll_month', 'payroll_month', 'payroll_month', 'terms'], []], array_map(static fn (array $mission): array => array_column($mission['setup'], 'kind'), $shipped));
        self::assertSame(['exit', 'hire', 'payroll_month'], array_column($shipped[1]['answer'], 'kind'));
        $forced = $shipped[1]['plays'][0]['gestures'][2];
        self::assertSame('payroll_month', $forced['kind']);
        $lines = $forced['forced']['T08'];
        self::assertSame(['1520'], array_map(strval(...), array_keys($lines)));
        self::assertSame([['2311.23', '1.5', null]], array_values(array_map(static fn (PayslipForcing $line): array => [(string) $line->base, (string) $line->employeeRate, $line->employeeAmount], $lines)), 'L’indemnité légale : 1,5 mois de 2 311,23.');
        // Neither statement gives what the student is to find.
        foreach ([['12 heures', '12 h à', '1 688', '1 221'], ['2,5 mois', '5 661', '919,81', '3 mois', '6 590'], ['14/04', 'la veille', '5 jours']] as $i => $answers) {
            foreach ($answers as $answer) {
                self::assertStringNotContainsString($answer, $shipped[$i]['statement']);
            }
        }
    }

    /** The deposits on the simulated social portal and the NIR completed (lot 13, step 13.6). */
    public function testTheDepositsAreRead(): void
    {
        $answer = fn (string $gesture): array => $this->read($gesture)->missions[0]['answer'][0];
        $month = new \DateTimeImmutable('2026-08-01');
        self::assertEquals(['kind' => 'dsn', 'month' => $month, 'replaces' => false, 'rejected' => false], $answer("dsn: {month: '2026-08'}"));
        self::assertEquals(['kind' => 'dsn', 'month' => $month, 'replaces' => true, 'rejected' => true], $answer("replace: {dsn: {month: '2026-08', rejected: true}}"));
        self::assertSame(['kind' => 'nir', 'number' => 'A06', 'nir' => '203026938417300'], $answer("nir: {number: A06, nir: '203026938417300'}"));
        $event = $answer("event: {nature: sick_leave, number: T07, first_day: '2026-04-07', last_worked_on: '2026-04-07', worked_on_first_day: true, expected_end: '2026-04-24', noticed_on: '2026-04-07'}");
        self::assertSame('event', $event['kind']);
        self::assertFalse($event['replaces']);
        self::assertSame(['T07', ['firstDay' => '2026-04-07', 'lastWorkedOn' => '2026-04-07', 'workedOnFirstDay' => '1', 'expectedEnd' => '2026-04-24', 'noticedOn' => '2026-04-07']], [$event['draft']->employee, $event['draft']->values]);
        $end = $answer("replace: {event: {nature: contract_end, number: S011, last_worked_on: '2026-09-30', interview_on: '2026-09-01', ended_by: employer}}");
        self::assertSame('event', $end['kind']);
        self::assertTrue($end['replaces']);
        self::assertSame(['lastWorkedOn' => '2026-09-30', 'interviewOn' => '2026-09-01', 'endedBy' => 'employer'], $end['draft']->values);
    }

    public function testTheCardsGroupsBecomeItsFields(): void
    {
        $gesture = "payroll_month: {month: '2026-10', post: false, elements: {S009: {quantity: {'1221': '21'}, amount: {'1240': '64.80'}, sick_leave: {from: '2026-10-12', to: '2026-10-21'}, unpaid_days: '1', public_holidays: {'2026-10-01': worked_paid}},"
            ." S010: {compensatory_leave: {hours: '70', days_taken: '10', days_acquired: '10', reference_gross: '26000.00'}, severance: {reference_salary: '2600.00'}}}}";
        $month = $this->read($gesture)->missions[0]['answer'][0];
        self::assertSame('payroll_month', $month['kind']);
        self::assertFalse($month['post']);
        self::assertSame(['quantity.1221' => '21', 'amount.1240' => '64.80', 'sickLeave.from' => '2026-10-12', 'sickLeave.to' => '2026-10-21', 'unpaidDays' => '1', 'publicHolidays.2026-10-01' => 'worked_paid'], $month['typed']['S009']);
        self::assertSame(['compensatoryLeave.hours' => '70', 'compensatoryLeave.daysTaken' => '10', 'compensatoryLeave.daysAcquired' => '10', 'compensatoryLeave.referenceGross' => '26000.00', 'severance.referenceSalary' => '2600.00'], $month['typed']['S010']);
    }

    public function testTermsAndTheProposalOfTheSickPayAreRead(): void
    {
        $file = $this->read("terms: {number: S009, from: '2026-09-01', salary: '1868.00', level: N1}", 'propose');
        $terms = $file->missions[0]['answer'][0];
        self::assertSame(['terms', 'S009', '2026-09-01', 186_800, 'N1'], ['terms' === $terms['kind'] ? 'terms' : '', $terms['number'] ?? '', $terms['from']->format('Y-m-d'), $terms['salary']->cents, $terms['level']]);
        $month = $this->read("payroll_month: {month: '2026-10', propose: [S009]}")->missions[0]['answer'][0];
        self::assertSame(['S009'], $month['propose']);
        self::assertSame([], $this->read(self::MONTH)->missions[0]['answer'][0]['propose'] ?? ['x']);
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
        yield 'DSN sans mois' => ['dsn: {}', 'propose', 'missions[0].answer[0].dsn : {month} est attendu'];
        yield 'signalement mensuel' => ['event: {nature: monthly, number: S010}', 'propose', 'missions[0].answer[0].event : une nature'];
        yield 'signalement, date d’une autre nature' => ["event: {nature: contract_end, number: S010, return_on: '2026-04-30'}", 'propose', 'missions[0].answer[0].event.return_on'];
        yield 'remplacement d’une sortie' => ['replace: {exit: {number: S010}}', 'propose', 'missions[0].answer[0].replace : « dsn » ou « event »'];
        yield 'numéro de sécurité sociale en nombre' => ['nir: {number: S010, nir: 203026938417300}', 'propose', 'missions[0].answer[0].nir : {number, nir}'];
        yield 'conditions sans salaire' => ["terms: {number: S009, from: '2026-09-01', salary: 1868}", 'propose', 'missions[0].answer[0].terms : {number, from, salary}'];
        yield 'maintien proposé sans liste' => ["payroll_month: {month: '2026-10', propose: S009}", 'propose', 'payroll_month.propose : une liste de matricules'];
        yield 'mois illisible' => ['payroll_month: {month: avril}', 'propose', 'missions[0].answer[0].payroll_month.month'];
        yield 'mois, clé inconnue' => ["payroll_month: {month: '2026-04', pay: true}", 'propose', 'missions[0].answer[0].payroll_month.pay'];
        yield 'valeur qui n’est pas un texte' => ["payroll_month: {month: '2026-04', elements: {S002: {rate: {'1010': 10}}}}", 'propose', 'payroll_month.elements.S002.rate.1010'];
        yield 'champ de carte inconnu' => ["payroll_month: {month: '2026-04', elements: {S002: {bonus: {'1010': '10'}}}}", 'propose', 'payroll_month.elements.S002.bonus'];
        yield 'partie de groupe inconnue' => ["payroll_month: {month: '2026-08', elements: {S002: {paid_leave: {days: '15'}}}}", 'propose', 'payroll_month.elements.S002.paid_leave.days'];
        yield 'ligne forcée, champ inconnu' => ["payroll_month: {month: '2026-04', elements: {S002: {forced: {'1520': {total: '1.00'}}}}}", 'propose', 'payroll_month.elements.S002.forced.1520.total'];
        yield 'ligne forcée négative' => ["payroll_month: {month: '2026-04', elements: {S002: {forced: {'1520': {amount: '-1.00'}}}}}", 'propose', 'payroll_month.elements.S002.forced.1520.amount'];
        yield 'écriture passée sous « Laisser saisir »' => [self::MONTH, 'let_enter', 'missions[0].answer[0].payroll_month.post'];
    }

    #[DataProvider('malformed')]
    public function testAFileOfTheWrongShapeIsRefusedWithItsKey(string $gesture, string $behaviour, string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($key);
        $this->read($gesture, $behaviour);
    }

    public function testAnUnknownYearOfClassIsRefused(): void
    {
        $file = $this->directory.'/annee.yaml';
        file_put_contents($file, str_replace("  - title: Paie\n", "  - title: Paie\n    class_level: third\n", self::yaml(self::MONTH, 'propose', 'paie')));
        $this->expectExceptionMessage('missions[0].class_level');
        DemoPayrollMissionFile::read($file);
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
