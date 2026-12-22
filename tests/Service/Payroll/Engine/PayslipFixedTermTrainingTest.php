<?php

declare(strict_types=1);

namespace App\Tests\Service\Payroll\Engine;

use App\Entity\Dossier\Dossier;
use App\Entity\Payroll\PayrollBody;
use App\Enum\Payroll\ContractType;
use App\Service\Dossier\Demo\DemoPayrollFile;
use App\Service\Payroll\Engine\PayslipAdjustments;
use App\Service\Payroll\Engine\PayslipCalculator;
use App\Service\Payroll\Engine\PayslipEmployee;
use App\Service\Payroll\Engine\PayslipInput;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Engine\PayslipVariables;
use App\Service\Payroll\Engine\PayslipYearToDate;
use App\Service\Payroll\Payslip\PayslipLineCells;
use App\Service\Payroll\Plan\PayrollItemRules;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use PHPUnit\Framework\TestCase;

/**
 * The employer's contribution to the training account of the holders of fixed-term contracts (CPF-CDD, step 9B.10b):
 * 1 % of their pay whatever the headcount (article L6331-6 of the code du travail; entreprendre.service-public.gouv.fr,
 * fiche F22570, read on 22/12/2026). An apprentice pays none; a contract become permanent pays none from then on;
 * seasonal, aided and professionnalisation contracts neither, taken off by hand. The rubrique is the Trois Rivières
 * case's own: the standard plan does not carry it.
 */
final class PayslipFixedTermTrainingTest extends TestCase
{
    use StandardPlanFixture;

    public function testOnePercentOfTheGrossPayOfAFixedTermContract(): void
    {
        foreach (['8.69', '11.4'] as $headcount) {
            $row = $this->row(ContractType::FixedTerm, headcount: $headcount);
            // 1 837,64 × 1 % = 18,3764 → 18,38, the employer's alone.
            self::assertSame(['1837.64', '1', '18.38', '0.00'], [(string) $row?->base, (string) $row?->employerRate?->strippedOfTrailingZeros(), (string) $row?->employerAmount?->toDecimal(), (string) $row?->employeeAmount->toDecimal()]);
        }
    }

    public function testNoneOnAnotherContract(): void
    {
        self::assertNull($this->row(ContractType::Permanent));
        self::assertNull($this->row(ContractType::Apprenticeship));
    }

    /** What the fiche does not tell apart (a seasonal or an aided contract) is taken off by hand, though the rate is the law's. */
    public function testItIsRemovedByHand(): void
    {
        self::assertNull($this->row(ContractType::FixedTerm, new PayslipAdjustments(removed: ['2655'])));
        self::assertTrue(PayslipLineCells::removable($this->rubrique()));
    }

    private function row(ContractType $contract, ?PayslipAdjustments $adjustments = null, string $headcount = '11.4'): ?PayslipRow
    {
        $employee = new PayslipEmployee('Salarié', false, $contract, '151.67', Money::euros('1837.64'), null, new \DateTimeImmutable('2026-01-05'));

        return PayslipCalculator::calculate(new PayslipInput($employee, PayslipVariables::none(), self::regulatoryOn('2026-03-31'), [...self::standardPlan(), $this->rubrique()], self::establishment($headcount, '0.8'), PayslipYearToDate::none(), $adjustments ?? PayslipAdjustments::none()))->row('2655');
    }

    private function rubrique(): PayrollItemSpec
    {
        $dossier = (new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor();
        foreach (DemoPayrollFile::read(__DIR__.'/../../../../fixtures/cases/trois-rivieres/payroll.yaml')->items as $item) {
            if ('2655' === $item['draft']->code) {
                return PayrollItemRules::check($item['draft'], new PayrollBody($dossier, $item['body'] ?? throw new \LogicException('2655 has no body.'), 'Urssaf', '')) ?? throw new \LogicException('2655 does not pass the rules.');
            }
        }

        throw new \LogicException('No rubrique 2655.');
    }
}
