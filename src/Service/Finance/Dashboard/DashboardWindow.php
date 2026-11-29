<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

/** A window the dashboard reads: two days inside one exercise, both included, and how it is named. */
final readonly class DashboardWindow
{
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public \DateTimeImmutable $exerciseStart,
        public string $label,
    ) {
    }

    /** Calendar days, both ends included. */
    public function days(): int
    {
        return (int) $this->from->diff($this->to)->days + 1;
    }
}
