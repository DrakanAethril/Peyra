<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Declaration;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\Employee;
use App\Entity\Payroll\EmploymentTerms;
use App\Entity\Payroll\MonthlyPayslip;
use App\Enum\Payroll\ContractType;
use App\Enum\Payroll\ExitReason;
use App\Enum\Payroll\PublicHolidayEntry;
use App\Enum\Payroll\Sex;
use App\Enum\Payroll\WorkingTime;
use App\Service\Payroll\Declaration\PayrollVariablesExport;
use App\Service\Payroll\Engine\PaidLeave;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The variables of a month in a spreadsheet (step 4.6): the last payslip's own elements follow the card's
 * when the month ends a contract (review 4.7) - Yanis Chabert's fixed-term contract, ended on 30/09/2026.
 */
final class PayrollVariablesExportTest extends TestCase
{
    public function testTheEndOfContractElementsOfTheLastPayslip(): void
    {
        $dossier = (new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor();
        $yanis = new Employee($dossier, 'S011', 'Chabert', 'Yanis', Sex::Male, new \DateTimeImmutable('2005-02-14'), ContractType::FixedTerm, new \DateTimeImmutable('2026-04-01'));
        $yanis->addTerms(new EmploymentTerms($yanis, new \DateTimeImmutable('2026-04-01'), 'Aide-menuisier', '', false, WorkingTime::FullTime, '151.67', Money::euros('1950.00')));
        $yanis->leave(ExitReason::FixedTermEnd, null, new \DateTimeImmutable('2026-09-30'));
        $month = new \DateTimeImmutable('2026-09-01');
        $payslip = new MonthlyPayslip($yanis, $month);
        $payslip->calculated(new PayslipElements(amounts: ['1500' => Money::euros('9750.00')], compensatoryLeave: new PaidLeave('87.5', '15', '15', Money::euros('9750.00')))->toArray(), [], false);

        self::assertNotContains('Jours fériés', array_map(static fn ($column): string => $column->title, PayrollVariablesExport::table($month, new \DateTimeImmutable('2026-09-30'), [], false, [['employee' => $yanis, 'payslip' => $payslip]])->columns));

        $table = PayrollVariablesExport::table($month, new \DateTimeImmutable('2026-09-30'), [], false, [['employee' => $yanis, 'payslip' => $payslip]], true, ['1500']);
        $columns = array_map(static fn ($column): string => $column->title, $table->columns);
        $row = $table->rows()[0];
        $at = static fn (string $label): mixed => $row[array_search($label, $columns, true)];

        self::assertEquals(Money::euros('9750.00'), $at('Fin de CDD : brut du contrat des mois précédents'));
        self::assertSame(['15', '87,5', '15'], [$at('Congés non pris : jours restants'), $at('Congés non pris : heures'), $at('Congés : jours acquis')]);
        self::assertEquals(Money::euros('9750.00'), $at('Congés : brut de référence avant ce mois'));
        self::assertNull($at('Indemnité de rupture : salaire de référence'));
        self::assertNotContains('Fin de CDD : brut du contrat des mois précédents', array_map(static fn ($column): string => $column->title, PayrollVariablesExport::table($month, new \DateTimeImmutable('2026-09-30'), [], false, [['employee' => $yanis, 'payslip' => $payslip]])->columns));
    }

    /** What the public holidays were (step 9D.4), and a contract that is seasonal, said to whoever prepares the pay. */
    public function testThePublicHolidaysAndTheSeason(): void
    {
        $dossier = (new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor();
        $employee = new Employee($dossier, 'H13', 'Faure', 'Léo', Sex::Male, new \DateTimeImmutable('2004-02-14'), ContractType::FixedTerm, new \DateTimeImmutable('2026-07-01'));
        $employee->contract(ContractType::FixedTerm, new \DateTimeImmutable('2026-07-01'), null, null, new \DateTimeImmutable('2026-08-31'), 'Saison d’été', null, null, 8);
        $employee->addTerms(new EmploymentTerms($employee, new \DateTimeImmutable('2026-07-01'), 'Commis', '', false, WorkingTime::FullTime, '151.67', Money::euros('1900.00')));
        $payslip = new MonthlyPayslip($employee, new \DateTimeImmutable('2026-07-01'));
        $payslip->calculated(new PayslipElements(publicHolidays: ['2026-07-14' => PublicHolidayEntry::Worked])->toArray(), [], false);
        $table = PayrollVariablesExport::table(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-07-31'), [], false, [['employee' => $employee, 'payslip' => $payslip]]);
        $columns = array_map(static fn ($column): string => $column->title, $table->columns);

        self::assertSame('14/07/2026 : travaillé, sans compensation due', $table->rows()[0][array_search('Jours fériés', $columns, true)]);
        self::assertContains(ContractType::FixedTerm->label().' saisonnier', $table->rows()[0]);

        // The initial term has its column only when one is typed (step 14.1).
        self::assertNotContains('Terme initial du CDD', $columns);
        $employee->contract(ContractType::FixedTerm, new \DateTimeImmutable('2026-07-01'), null, null, new \DateTimeImmutable('2026-10-31'), 'Saison d’été', null, null, 8, new \DateTimeImmutable('2026-08-31'));
        $table = PayrollVariablesExport::table(new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-07-31'), [], false, [['employee' => $employee, 'payslip' => $payslip]]);
        self::assertSame('Terme initial du CDD', $table->columns[array_key_last($table->columns)]->title);
        self::assertEquals(new \DateTimeImmutable('2026-08-31'), $table->rows()[0][array_key_last($table->columns)]);
    }
}
