<?php

declare(strict_types=1);

namespace App\Tests\Service\Dossier\Demo;

use App\Enum\Payroll\AbsenceMethod;
use App\Service\Dossier\Demo\DemoPayslipFile;
use PHPUnit\Framework\TestCase;

/** The method a file of payslips values an absence at (step 9B.6b). */
final class DemoPayslipFileTest extends TestCase
{
    public function testAFileNamesItsAbsenceMethodOrKeepsTheOldOne(): void
    {
        self::assertSame(AbsenceMethod::RealHours, DemoPayslipFile::fromArray(['absence_method' => 'real_hours', 'months' => []], 'payslips.yaml')->absenceMethod);
        self::assertSame(AbsenceMethod::BEFORE_THE_CHOICE, DemoPayslipFile::fromArray(['months' => []], 'payslips.yaml')->absenceMethod);
    }

    public function testAnUnknownMethodIsRefused(): void
    {
        $this->expectExceptionMessage('payslips.yaml : absence_method');
        DemoPayslipFile::fromArray(['absence_method' => 'calendar', 'months' => []], 'payslips.yaml');
    }
}
