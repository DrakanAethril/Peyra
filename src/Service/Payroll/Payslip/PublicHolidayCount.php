<?php

declare(strict_types=1);

namespace App\Service\Payroll\Payslip;

use App\Enum\Payroll\PublicHolidayEntry;
use App\Service\Payroll\Agreement\PublicHolidayRights;

/**
 * An employee's guaranteed public holidays of a year (1979, step 9D.4), pure: the days their validated payslips granted - off with pay,
 * paid once more, or given back as rest - since the right opened, against the number guaranteed. 1 May is besides them. The days granted
 * beyond the guarantee are the others the agreement gives: nothing is left then.
 */
final readonly class PublicHolidayCount
{
    private function __construct(
        public PublicHolidayRights $rights,
        public int $off,
        public int $paid,
        public int $rest,
    ) {
    }

    /** @param list<array{month: ?PublicHolidayMonth, entries: array<string, PublicHolidayEntry>}> $payslips the year's, validated */
    public static function of(PublicHolidayRights $rights, array $payslips): self
    {
        $off = $paid = $rest = 0;
        foreach ($payslips as $payslip) {
            foreach ($payslip['month']->days ?? [] as $date => $day) {
                $entry = $payslip['entries'][$date] ?? $day['default'];
                if (!$rights->isOpen($day['day']) || PublicHolidayRights::isMayFirst($day['day'])) {
                    continue;
                }
                $off += PublicHolidayEntry::DayOff === $entry ? 1 : 0;
                $paid += $entry->paysDay() ? 1 : 0;
                $rest += $entry->givesRest() ? 1 : 0;
            }
        }

        return new self($rights, $off, $paid, $rest);
    }

    public function granted(): int
    {
        return $this->off + $this->paid + $this->rest;
    }

    public function remaining(): int
    {
        return max(0, $this->rights->guaranteedDays - $this->granted());
    }
}
