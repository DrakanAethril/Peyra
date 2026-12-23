<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Entity\Payroll\MonthlyPayslip;
use App\Service\Payroll\Engine\Payslip;
use App\Service\Payroll\Payslip\PayslipElements;
use App\Service\Payroll\Payslip\PayslipSnapshot;
use App\Service\Payroll\Payslip\SickLeave;
use App\Service\Payroll\Payslip\SnapshotReader;

/**
 * A validated payslip as a filing declared it (lot 13, § 5.1), frozen a second time: a payslip may be cancelled after the
 * filing, the filing says what was sent that day. It is the payslip's own snapshot - lines, figures, year to date, what
 * the month added - without the explanations, which only the screen reads; beside it, the absences typed on the payslip.
 */
final readonly class FiledPay
{
    private const array NO_EXPLANATION = ['formula' => '', 'base' => '', 'rate' => '', 'source' => null, 'notes' => []];

    /** @param array<string, mixed> $snapshot PayslipSnapshot::toArray() without its explanations */
    private function __construct(private array $snapshot, public ?SickLeave $sickLeave, public int $unpaidDays)
    {
    }

    public static function of(MonthlyPayslip $payslip): self
    {
        $elements = PayslipElements::fromArray($payslip->getElements());

        return self::ofSnapshot($payslip->getFrozen() ?? [], $elements->sickLeave, $elements->unpaidDays);
    }

    /** @param array<string, mixed> $snapshot */
    public static function ofSnapshot(array $snapshot, ?SickLeave $sickLeave = null, int $unpaidDays = 0): self
    {
        $rows = [];
        foreach (\is_array($snapshot['rows'] ?? null) ? $snapshot['rows'] : [] as $row) {
            $rows[] = \is_array($row) ? ['explanation' => self::NO_EXPLANATION] + $row : $row;
        }
        $snapshot['rows'] = $rows;
        if (\is_array($snapshot['totals'] ?? null)) {
            $snapshot['totals']['explanations'] = [];
        }
        if (\is_array($snapshot['generalReduction'] ?? null)) {
            $snapshot['generalReduction']['steps'] = [];
        }

        return new self($snapshot, $sickLeave, $unpaidDays);
    }

    public function payslip(): Payslip
    {
        return PayslipSnapshot::fromArray($this->snapshot);
    }

    /** @return array<string, int> what the month added to each figure of the year, in cents (PayslipSnapshot::YEAR_FIGURES) */
    public function monthFigures(): array
    {
        return PayslipSnapshot::monthFigures($this->snapshot);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['payslip' => $this->snapshot, 'sickLeave' => $this->sickLeave?->toArray(), 'unpaidDays' => $this->unpaidDays];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $snapshot = [];
        foreach (\is_array($data['payslip'] ?? null) ? $data['payslip'] : [] as $key => $value) {
            $snapshot[(string) $key] = $value;
        }

        return new self($snapshot, SickLeave::fromArray($data['sickLeave'] ?? null), (new SnapshotReader($data))->int('unpaidDays'));
    }
}
