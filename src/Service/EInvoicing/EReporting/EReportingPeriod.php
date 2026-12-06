<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

use App\Service\Shared\FrenchFormat;

/** A period of the e-reporting (lot 6, step 6.3h): a decade, a month or a civil bimester, and the day its transmission falls due. */
final readonly class EReportingPeriod
{
    public function __construct(
        public string $kind,
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public \DateTimeImmutable $dueOn,
    ) {
    }

    /** Its address: its first day. */
    public function key(): string
    {
        return $this->start->format('Y-m-d');
    }

    /** « 1re décade de novembre 2026 », « novembre 2026 », « janvier-février 2026 ». */
    public function label(): string
    {
        return match ($this->kind) {
            EReportingFrequency::DECADE => \sprintf('%s décade %s', match ((int) $this->start->format('j')) {
                1 => '1re',
                11 => '2e',
                default => '3e',
            }, FrenchFormat::ofPeriod($this->start)),
            EReportingFrequency::BIMESTER => \sprintf('%s-%s', explode(' ', FrenchFormat::period($this->start))[0], FrenchFormat::period($this->end)),
            default => FrenchFormat::period($this->start),
        };
    }

    /** « du 01/11/2026 au 10/11/2026 ». */
    public function span(): string
    {
        return \sprintf('du %s au %s', FrenchFormat::date($this->start), FrenchFormat::date($this->end));
    }

    public function contains(\DateTimeImmutable $day): bool
    {
        return $day >= $this->start && $day <= $this->end;
    }
}
