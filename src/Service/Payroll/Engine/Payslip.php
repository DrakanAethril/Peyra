<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayslipLine;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * A calculated payslip (lot 4, step 4.3): its lines in the order of the plan de paie (gross pay,
 * contributions, items not subject, deductions from the net), the gross pay, the general reduction
 * with its imputation when there is one, the figures under the lines (net, tax, cost) and the
 * employee's year to date after it.
 *
 * A line of the clarified payslip is the sum of its rubriques' amounts, each already rounded to the
 * cent (the rounding rule, DECISIONS 4.3b): never its base times a summed rate rounded once.
 */
final readonly class Payslip
{
    /** @param list<PayslipRow> $rows */
    public function __construct(
        public array $rows,
        public Money $gross,
        public ?GeneralReduction $generalReduction,
        public PayslipTotals $totals,
        public PayslipYearToDate $yearToDate,
    ) {
    }

    public function row(string $code): ?PayslipRow
    {
        foreach ($this->rows as $row) {
            if ($row->code === $code) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether the base typed on the withholding tax's line, the one deduction calculated with a rate, is another than the calculated
     * one (step 15.1). Typed to the same, as a student types every cell from level B on, it changes nothing and says nothing.
     */
    public function forcesWithholdingBase(): bool
    {
        return !$this->withholdingBase()->equals($this->totals->withholdingBase());
    }

    /** What the withholding tax is calculated on: the base forced on its line, else the totals' (net taxable, less a short contract's allowance). */
    public function withholdingBase(): Money
    {
        $forced = $this->forcedWithholdingBase();

        return null === $forced ? $this->totals->withholdingBase() : Money::euros($forced->toScale(2, RoundingMode::HalfUp));
    }

    private function forcedWithholdingBase(): ?BigDecimal
    {
        foreach ($this->rows as $row) {
            if (PayrollItemKind::Deduction === $row->kind && null !== $row->employeeRate && $row->isForced('base')) {
                return $row->base;
            }
        }

        return null;
    }

    /** @return array{employee: Money, employer: Money} the shares of the rubriques summed under that line of the clarified payslip */
    public function lineTotal(PayslipLine $line): array
    {
        $rows = array_filter($this->rows, static fn (PayslipRow $row): bool => $row->line === $line);

        return [
            'employee' => Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employeeAmount, $rows)),
            'employer' => Money::sum(array_map(static fn (PayslipRow $row): Money => $row->employerAmount ?? Money::zero(), $rows)),
        ];
    }
}
