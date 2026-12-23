<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Service\Mission\Correction\PayrollComparator;
use App\Service\Mission\Correction\PayrollGap;
use App\Service\Payroll\Employee\EmployeeFacts;
use App\Service\Shared\FrenchFormat;
use PHPUnit\Framework\TestCase;

/**
 * A student's employees against the answer key (step 9A.12; conception § 16.4, lot 9 § 2.11 and 4.6), on facts written
 * by hand for Menuiserie Vasseur under IDCC 3222: the level given (exactly), the trial period (article 14 of the text of
 * 19 January 2017: 3 months for the techniciens et agents de maîtrise), the notice retained and the indemnity of the exit
 * (to the cent), with the counts the correction screen prints.
 *
 * @phpstan-import-type EmployeeFact from EmployeeFacts
 * @phpstan-import-type ExitFact from EmployeeFacts
 */
final class PayrollComparatorTest extends TestCase
{
    public function testTheSameFactsHaveNoGap(): void
    {
        $expected = [self::fact('S002', 'Élodie Masson', 'TAM-N6E1', '3 mois')];

        $comparison = PayrollComparator::compare($expected, $expected);

        self::assertSame([], $comparison->gaps);
        self::assertSame(2, $comparison->expectedCount);
        self::assertSame(2, $comparison->conformingCount);
    }

    public function testAWrongLevelIsAGapComparedExactly(): void
    {
        // Accord du 29 janvier 2025, annexe: TAM-N5E3 and TAM-N6E1 are two levels of the same category, each its own minimum.
        $comparison = PayrollComparator::compare(
            [self::fact('S002', 'Élodie Masson', 'TAM-N6E1')],
            [self::fact('S002', 'Élodie Masson', 'TAM-N5E3', '3 mois')],
        );

        self::assertCount(1, $comparison->gaps);
        $gap = $comparison->gaps[0];
        self::assertSame(['level', 'TAM-N6E1', 'TAM-N5E3'], [$gap->point, $gap->expected, $gap->found]);
        self::assertSame('Paie · S002 Élodie Masson · niveau : TAM-N6E1 attendu, TAM-N5E3 saisi.', $gap->sentence());
        self::assertSame([1, 0], [$comparison->expectedCount, $comparison->conformingCount]);
    }

    public function testAWrongModalityIsAGapAndAnOldAnswerKeyHasNone(): void
    {
        $fact = self::fact('A03', 'Salarié', 'IC2.3');
        $comparison = PayrollComparator::compare([$fact + ['modality' => 'modalite_3']], [$fact + ['modality' => 'modalite_1']]);

        self::assertSame([['modality', 'modalite_3', 'modalite_1']], array_map(static fn (PayrollGap $gap): array => [$gap->point, $gap->expected, $gap->found], $comparison->gaps));
        self::assertSame([2, 1], [$comparison->expectedCount, $comparison->conformingCount]);
        // An answer key recorded before step 9C.1 does not name the modality: it asks nothing about it.
        self::assertSame([], PayrollComparator::compare([$fact], [$fact + ['modality' => 'modalite_1']])->gaps);
    }

    public function testATrialPeriodLongerThanTheAgreementAllowsIsAGap(): void
    {
        // Article 14: a technicien or agent de maîtrise is on trial for 3 months; « 4 mois » is the cadres' duration.
        $comparison = PayrollComparator::compare(
            [self::fact('S002', 'Élodie Masson', null, '3 mois')],
            [self::fact('S002', 'Élodie Masson', 'TAM-N6E1', '4 mois')],
        );

        self::assertCount(1, $comparison->gaps);
        self::assertSame(['trialPeriod', '3 mois', '4 mois'], [$comparison->gaps[0]->point, $comparison->gaps[0]->expected, $comparison->gaps[0]->found]);
        self::assertSame('Paie · S002 Élodie Masson · période d’essai : 3 mois attendu, 4 mois saisi.', $comparison->gaps[0]->sentence());
    }

    public function testATrialPeriodIsReadSpacesAndCaseAside(): void
    {
        $comparison = PayrollComparator::compare(
            [self::fact('S002', 'Élodie Masson', null, '3 mois')],
            [self::fact('S002', 'Élodie Masson', null, ' 3  Mois ')],
        );

        self::assertSame([], $comparison->gaps);
    }

    public function testANoticeIsTheDayNotifiedAndTheLastDay(): void
    {
        // Article 49 of IDCC 3222: an ouvrier resigning owes 1 month from the notification - 15/04 to 15/05; the student
        // stopped the contract on 30/04.
        $comparison = PayrollComparator::compare(
            [self::fact('S001', 'Karim Benali', exit: self::exit('2026-04-15', '2026-05-15'))],
            [self::fact('S001', 'Karim Benali', 'N3E2', exit: self::exit('2026-04-15', '2026-04-30'))],
        );

        self::assertCount(1, $comparison->gaps);
        self::assertSame('notice', $comparison->gaps[0]->point);
        self::assertSame('notifié le 15/04/2026, dernier jour le 15/05/2026', $comparison->gaps[0]->expected);
        self::assertSame('notifié le 15/04/2026, dernier jour le 30/04/2026', $comparison->gaps[0]->found);
    }

    public function testAnExitNotRecordedIsAGapWithNothingFound(): void
    {
        $comparison = PayrollComparator::compare(
            [self::fact('S001', 'Karim Benali', exit: self::exit(null, '2026-05-15'))],
            [self::fact('S001', 'Karim Benali', 'N3E2')],
        );

        self::assertSame('dernier jour le 15/05/2026', $comparison->gaps[0]->expected);
        self::assertNull($comparison->gaps[0]->found);
        self::assertSame('Paie · S001 Karim Benali · préavis : dernier jour le 15/05/2026 attendu, rien de saisi.', $comparison->gaps[0]->sentence());
    }

    public function testAnIndemnityIsComparedToTheCent(): void
    {
        $comparison = PayrollComparator::compare(
            [self::fact('S001', 'Karim Benali', indemnity: 123456)],
            [self::fact('S001', 'Karim Benali', indemnity: 123455)],
        );

        self::assertCount(1, $comparison->gaps);
        self::assertSame(['indemnity', '1'.FrenchFormat::THIN.'234,56'.FrenchFormat::NBSP.'€', '1'.FrenchFormat::THIN.'234,55'.FrenchFormat::NBSP.'€'], [$comparison->gaps[0]->point, $comparison->gaps[0]->expected, $comparison->gaps[0]->found]);
    }

    public function testAMissingEmployeeCountsEveryPointFaulty(): void
    {
        $comparison = PayrollComparator::compare(
            [self::fact('S002', 'Élodie Masson', 'TAM-N6E1', '3 mois')],
            [self::fact('S001', 'Karim Benali', 'N3E2')],
        );

        self::assertCount(1, $comparison->gaps);
        self::assertSame('employee', $comparison->gaps[0]->point);
        self::assertSame('Paie · S002 Élodie Masson : salarié introuvable dans le dossier.', $comparison->gaps[0]->sentence());
        self::assertSame([2, 0], [$comparison->expectedCount, $comparison->conformingCount]);
    }

    public function testAHireUnderAnotherMatriculeIsFoundByName(): void
    {
        $comparison = PayrollComparator::compare(
            [self::fact('S002', 'Élodie Masson', 'TAM-N6E1', '3 mois')],
            [self::fact('S001', 'Karim Benali', 'N3E2'), self::fact('S003', 'élodie  masson', 'TAM-N6E1', '3 mois')],
        );

        self::assertSame([], $comparison->gaps);
        self::assertSame(2, $comparison->conformingCount);
    }

    public function testTwoStudentsWithTheSameErrorShareTheSignature(): void
    {
        $expected = [self::fact('S002', 'Élodie Masson', 'TAM-N6E1')];
        $one = PayrollComparator::compare($expected, [self::fact('S002', 'Élodie Masson', 'TAM-N5E3')]);
        $two = PayrollComparator::compare($expected, [self::fact('S002', 'Élodie Masson', 'TAM-N5E3', '3 mois')]);

        self::assertSame($one->gaps[0]->signature(), $two->gaps[0]->signature());
        self::assertNotSame($one->gaps[0]->signature(), (new PayrollGap('S002 Élodie Masson', 'level', 'TAM-N6E1', 'C-N8E1'))->signature());
    }

    /**
     * @param ExitFact|null $exit
     *
     * @return EmployeeFact
     */
    private static function fact(string $number, string $name, ?string $level = null, ?string $trialPeriod = null, ?array $exit = null, ?int $indemnity = null): array
    {
        return ['number' => $number, 'name' => $name, 'level' => $level, 'trialPeriod' => $trialPeriod, 'exit' => $exit, 'indemnity' => $indemnity];
    }

    /** @return ExitFact */
    private static function exit(?string $notifiedOn, string $exitOn): array
    {
        return ['reason' => 'resignation', 'notifiedOn' => $notifiedOn, 'exitOn' => $exitOn];
    }
}
