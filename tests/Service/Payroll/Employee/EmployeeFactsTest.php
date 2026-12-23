<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Employee;

use App\Service\Payroll\Employee\EmployeeFacts;
use PHPUnit\Framework\TestCase;

/**
 * What the answer key records of the payroll (step 9A.12; conception § 16.4): only what its copy changed since it was
 * made - a field left as the template gave it is not the mission's answer, and an employee the copy did not touch is
 * not expected at all.
 *
 * @phpstan-import-type EmployeeFact from EmployeeFacts
 */
final class EmployeeFactsTest extends TestCase
{
    public function testAnEmployeeLeftAsTheTemplateGaveItIsNotRecorded(): void
    {
        $karim = self::fact('S001', 'N3E2', '2 mois');

        self::assertSame([], EmployeeFacts::outside([$karim], [$karim]));
    }

    public function testOnlyTheFieldsTheCopyChangedAreKept(): void
    {
        $before = self::fact('S001', 'N3E2', '2 mois');
        $after = self::fact('S001', 'N3E2', '2 mois', ['reason' => 'resignation', 'notifiedOn' => '2026-04-15', 'exitOn' => '2026-05-15'], 123456);

        self::assertSame([self::fact('S001', null, null, ['reason' => 'resignation', 'notifiedOn' => '2026-04-15', 'exitOn' => '2026-05-15'], 123456)], EmployeeFacts::outside([$after], [$before]));
    }

    public function testAHireBringsEveryFieldItHolds(): void
    {
        $hire = self::fact('S002', 'TAM-N6E1', '3 mois');

        self::assertSame([$hire], EmployeeFacts::outside([self::fact('S001', 'N3E2', '2 mois'), $hire], [self::fact('S001', 'N3E2', '2 mois')]));
    }

    public function testAHireWithNothingToCompareIsNotRecorded(): void
    {
        self::assertSame([], EmployeeFacts::outside([self::fact('S002', null, null)], []));
    }

    /**
     * @param array{reason: string, notifiedOn: ?string, exitOn: string}|null $exit
     *
     * @return EmployeeFact
     */
    private static function fact(string $number, ?string $level, ?string $trialPeriod, ?array $exit = null, ?int $indemnity = null): array
    {
        return ['number' => $number, 'name' => 'Salarié '.$number, 'level' => $level, 'modality' => null, 'trialPeriod' => $trialPeriod, 'exit' => $exit, 'indemnity' => $indemnity];
    }
}
