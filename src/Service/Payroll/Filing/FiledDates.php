<?php

declare(strict_types=1);

namespace App\Service\Payroll\Filing;

use App\Service\Payroll\Payslip\SnapshotReader;

/** The days a filing's frozen content keeps, « 2026-03-31 ». */
final class FiledDates
{
    public static function of(SnapshotReader $read, string $key): \DateTimeImmutable
    {
        return new \DateTimeImmutable($read->string($key));
    }

    public static function nullable(SnapshotReader $read, string $key): ?\DateTimeImmutable
    {
        $day = $read->nullableString($key);

        return null === $day ? null : new \DateTimeImmutable($day);
    }
}
