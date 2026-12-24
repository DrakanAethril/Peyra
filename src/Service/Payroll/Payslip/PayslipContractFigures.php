<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Entity\Payroll\Employee;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollRateSource;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipRow;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;

/**
 * The contract's figures shown beside a payslip (« Éléments du mois »): the monthly hours, the base salary and the
 * withholding rate, null for the neutral one. A payslip to calculate reads the fiche on the pay day. A validated one
 * reads its own frozen lines (review 12.R; its hours with the structural ones, step 9D.2), so that correcting the fiche moves nothing beside a payslip that did not
 * move - unless the line was typed or taken off by hand: it no longer says what the contract was, the fiche does.
 */
final readonly class PayslipContractFigures
{
    public function __construct(
        public string $monthlyHours,
        public Money $baseSalary,
        public ?string $withholdingRate,
    ) {
    }

    /**
     * @param ?Payslip              $frozen the payslip validated, null for one that is not
     * @param list<PayrollItemSpec> $plan
     */
    public static function of(Employee $employee, \DateTimeImmutable $payDay, ?Payslip $frozen, array $plan): self
    {
        $terms = $employee->termsAt($payDay);
        [$hours, $salary, $rate] = [$terms->getMonthlyHours(), $terms->getBaseSalary(), $employee->getWithholdingRate()];
        $specs = [];
        foreach ($plan as $spec) {
            $specs[$spec->code] = $spec;
        }
        $structural = array_find($frozen->rows ?? [], static fn (PayslipRow $row): bool => PayrollBase::StructuralHours === ($specs[$row->code] ?? null)?->base);
        foreach ($frozen->rows ?? [] as $row) {
            $spec = $specs[$row->code] ?? null;
            if (null === $spec || [] !== $row->forced) {
                continue;
            }
            $source = $spec->employeeRate->getSource();
            if (PayrollBase::ContractHours === $spec->base && PayrollRateSource::HourlyRate === $source && null !== $row->base) {
                $salary = $row->employeeAmount;
                $hours = [] === ($structural->forced ?? []) ? (string) $row->base->plus($structural->base ?? 0) : $hours;
            } elseif (PayrollRateSource::WithholdingRate === $source && null !== $row->employeeRate) {
                $rate = true === $frozen?->totals->neutralRate ? null : (string) $row->employeeRate;
            }
        }

        return new self($hours, $salary, $rate);
    }
}
