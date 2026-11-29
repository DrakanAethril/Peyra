<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Assets\Depreciation\DayCount;
use App\Service\Finance\Investment\LoanSchedule;
use App\Service\Shared\Money;

/**
 * Where a loan stands on a day (step 3.5), pure over its amortisation table (LoanSchedule) and its
 * dates: period k falls due `k × months` after the release (LoanDates).
 *
 * - **owed**: the capital still owed after the last instalment on or before the day (the capital
 *   itself before the first, nothing before the release);
 * - **accrued interest**: the running period's interest × its days elapsed after the last due date
 *   ÷ its days, both counted on a year of 360 days (DayCount, the demonstration's convention), half up
 *   to the cent - nothing on a due date;
 * - **within a year**: the amortisations falling due after the day and up to twelve months later; the
 *   rest of what is owed is due beyond (the annexe's « échéances des dettes », step 3.6).
 */
final readonly class LoanPosition
{
    private function __construct(
        public Money $owed,
        public Money $withinYear,
        public ?int $period,
        public ?\DateTimeImmutable $lastDue,
        public ?\DateTimeImmutable $nextDue,
        public Money $periodInterest,
        public int $elapsedDays,
        public int $periodDays,
        public Money $accrued,
    ) {
    }

    public static function at(LoanSchedule $schedule, \DateTimeImmutable $start, int $months, \DateTimeImmutable $day): self
    {
        if ($day < $start) {
            return new self(Money::zero(), Money::zero(), null, null, null, Money::zero(), 0, 0, Money::zero());
        }
        $owed = $schedule->capital;
        $within = Money::zero();
        $yearLater = LoanDates::after($day, 12);
        $running = null;
        foreach ($schedule->rows as $row) {
            $due = LoanDates::after($start, $row->period * $months);
            if ($due <= $day) {
                $owed = $row->closing;
            } else {
                $running ??= $row;
                if ($due <= $yearLater) {
                    $within = $within->plus($row->amortization);
                }
            }
        }
        if (null === $running) {
            return new self($owed, Money::zero(), null, null, null, Money::zero(), 0, 0, Money::zero());
        }
        $lastDue = LoanDates::after($start, ($running->period - 1) * $months);
        $nextDue = LoanDates::after($start, $running->period * $months);
        $elapsed = DayCount::days($lastDue->modify('+1 day'), $day);
        $length = DayCount::days($lastDue->modify('+1 day'), $nextDue);

        return new self($owed, $within, $running->period, $lastDue, $nextDue, $running->interest, $elapsed, $length, InventoryRounding::share($running->interest, $elapsed, $length));
    }

    public function beyondYear(): Money
    {
        return $this->owed->minus($this->withinYear);
    }
}
