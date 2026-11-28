<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Money;

/**
 * A line of the follow-up of the actual against the budget (lot 5, step 5.3): by month the budget,
 * the actual read in the accounting (null for a month not begun at the dossier's date) and the gap
 * (actual − budget); cumulated over the months read.
 */
final readonly class TrackingRow
{
    /**
     * @param list<Money>  $budget
     * @param list<?Money> $actual
     */
    public function __construct(
        public string $label,
        public array $budget,
        public array $actual,
        public bool $balance = false,
    ) {
    }

    public function gap(int $month): ?Money
    {
        return $this->actual[$month]?->minus($this->budget[$month]);
    }

    /** The months read: those whose actual is known. */
    public function read(): int
    {
        return \count(array_filter($this->actual, static fn (?Money $m): bool => null !== $m));
    }

    /** Over the months read: summed, or for a balance (the cash) the last one. */
    public function budgetToDate(): Money
    {
        $read = $this->read();
        if ($this->balance) {
            return 0 === $read ? Money::zero() : $this->budget[$read - 1];
        }

        return Money::sum(\array_slice($this->budget, 0, $read));
    }

    public function actualToDate(): Money
    {
        $read = $this->read();
        $actual = array_values(array_filter($this->actual, static fn (?Money $m): bool => null !== $m));
        if ($this->balance) {
            return 0 === $read ? Money::zero() : $actual[$read - 1];
        }

        return Money::sum($actual);
    }

    public function gapToDate(): Money
    {
        return $this->actualToDate()->minus($this->budgetToDate());
    }
}
