<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Enum\Payroll\AgreementClauseType;
use App\Enum\Payroll\PayrollBase;
use App\Enum\Payroll\PayrollItemKind;
use App\Enum\Payroll\PayrollRateSource;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Engine\PayslipPresence;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Payroll\Payslip\SnapshotReader;
use App\Service\Payroll\Plan\PayrollItemSpec;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * A month of a contract that ended, as its validated payslip paid it (lot 13, §§ 2.3 and 5.1), frozen: the days of the
 * contract in the month, the gross pay and the salary - the gross less the sums of the end of the contract -, the hours,
 * the absences, and the lines they come from. Hours with two decimals:
 *
 * - `contractHours`, the contract's for a whole month; `overtimeHours`, overtime and complementary hours;
 * - `absenceHours`, unpaid or sick, taken off the salary - kept by the employer or not, `rows` says it;
 * - `outsideHours`, the part of the month outside the contract, in the proportion taken off the salary;
 * - hours(), what is left: contract, plus overtime, less absences, less outside.
 *
 * Rubriques are recognised by what they stand on, never by their code.
 */
final readonly class FiledMonthPay
{
    /** @param list<FiledRow> $rows */
    public function __construct(
        public \DateTimeImmutable $month,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public Money $gross,
        public Money $salary,
        public string $contractHours,
        public string $overtimeHours,
        public string $absenceHours,
        public string $outsideHours,
        public ?SickLeave $sickLeave,
        public int $unpaidDays,
        public array $rows,
    ) {
    }

    /** @param array<string, PayrollItemSpec> $plan by code */
    public static function of(\DateTimeImmutable $month, \DateTimeImmutable $hiredOn, \DateTimeImmutable $exitOn, Payslip $payslip, array $plan, ?SickLeave $sickLeave, int $unpaidDays): self
    {
        $rows = [];
        $hours = ['contract' => BigDecimal::zero(), 'overtime' => BigDecimal::zero(), 'absence' => BigDecimal::zero()];
        [$salary, $basic, $outside] = [$payslip->gross, Money::zero(), Money::zero()];
        foreach ($payslip->rows as $row) {
            if (!\in_array($row->kind, [PayrollItemKind::Gross, PayrollItemKind::NotSubject], true)) {
                continue;
            }
            $spec = $plan['r'.$row->code] ?? null;
            $filed = new FiledRow($row->code, $row->label, $spec?->base, null === $row->base ? null : (string) $row->base, $row->employeeAmount, PayrollItemKind::Gross === $row->kind);
            $rows[] = $filed;
            if ($filed->gross && $filed->isRuptureSum()) {
                $salary = $salary->minus($row->employeeAmount);
            }
            if (null === $spec || null === $row->base) {
                continue;
            }
            $kind = match (true) {
                PayslipPresence::isSalary($spec) => 'contract',
                PayrollBase::EntryExitDays === $spec->base => 'outside',
                PayslipPresence::isAbsence($spec) => 'absence',
                self::isOvertime($spec) => 'overtime',
                default => null,
            };
            if ('outside' === $kind) {
                $outside = $outside->plus($row->employeeAmount->abs());
            } elseif (null !== $kind) {
                $hours[$kind] = $hours[$kind]->plus($row->base->abs());
                $basic = 'contract' === $kind ? $basic->plus($row->employeeAmount) : $basic;
            }
        }
        $outsideHours = $basic->isPositive() ? $hours['contract']->multipliedBy($outside->cents)->dividedBy($basic->cents, 2, RoundingMode::HalfUp) : BigDecimal::zero();
        $last = $month->modify('last day of this month');
        $text = static fn (BigDecimal $value): string => (string) $value->toScale(2, RoundingMode::HalfUp);

        return new self($month, max($hiredOn, $month), min($exitOn, $last), $payslip->gross, $salary, $text($hours['contract']), $text($hours['overtime']), $text($hours['absence']), $text($outsideHours), $sickLeave, $unpaidDays, $rows);
    }

    /** The hours paid of the month, absences and days outside the contract left out. */
    public function hours(): BigDecimal
    {
        $hours = BigDecimal::of($this->contractHours)->plus($this->overtimeHours)->minus($this->absenceHours)->minus($this->outsideHours);

        return $hours->isNegative() ? BigDecimal::zero()->toScale(2) : $hours;
    }

    /** @return list<FiledRow> the sums of the end of the contract this month paid */
    public function ruptureSums(): array
    {
        return array_values(array_filter($this->rows, static fn (FiledRow $row): bool => $row->isRuptureSum()));
    }

    public function ruptureTotal(): Money
    {
        return Money::sum(array_map(static fn (FiledRow $row): Money => $row->amount, $this->ruptureSums()));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'month' => $this->month->format('Y-m-d'),
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'gross' => $this->gross->cents,
            'salary' => $this->salary->cents,
            'contractHours' => $this->contractHours,
            'overtimeHours' => $this->overtimeHours,
            'absenceHours' => $this->absenceHours,
            'outsideHours' => $this->outsideHours,
            'sickLeave' => $this->sickLeave?->toArray(),
            'unpaidDays' => $this->unpaidDays,
            'rows' => array_map(static fn (FiledRow $row): array => $row->toArray(), $this->rows),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $read = new SnapshotReader($data);

        return new self(
            FiledDates::of($read, 'month'), FiledDates::of($read, 'from'), FiledDates::of($read, 'to'), $read->money('gross'), $read->money('salary'),
            $read->string('contractHours'), $read->string('overtimeHours'), $read->string('absenceHours'), $read->string('outsideHours'),
            SickLeave::fromArray($data['sickLeave'] ?? null), $read->int('unpaidDays'), array_map(FiledRow::read(...), $read->maps('rows')),
        );
    }

    /** Hours paid on top of the contract's: not the premium of a public holiday, whose hours the salary already pays. */
    private static function isOvertime(PayrollItemSpec $spec): bool
    {
        $rate = $spec->employeeRate;

        return PayrollItemKind::Gross === $spec->kind && PayrollBase::EnteredHours === $spec->base && (PayrollRateSource::HourlyRateWithPremium === $rate->getSource()
            || (PayrollRateSource::Agreement === $rate->getSource() && AgreementClauseType::OvertimeBands->value === $rate->getReferenceKey()));
    }
}
