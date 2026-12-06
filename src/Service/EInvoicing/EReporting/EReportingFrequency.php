<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\EReporting;

/**
 * How often a dossier's regime transmits its transactions (lot 6, step 6.3h; dated value
 * `fiscal.ereporting.transactions`): by decade, by month or by civil bimester, and the day of the month each
 * period of a month falls due - a decade's three days, a month's or a bimester's one.
 */
final readonly class EReportingFrequency
{
    public const string DECADE = 'decade';
    public const string MONTH = 'month';
    public const string BIMESTER = 'bimester';

    /** @param list<int> $dueDays */
    public function __construct(public string $period, public array $dueDays)
    {
        if (!\in_array($period, [self::DECADE, self::MONTH, self::BIMESTER], true) || \count($dueDays) !== (self::DECADE === $period ? 3 : 1)) {
            throw new \UnexpectedValueException(\sprintf('An e-reporting frequency is a decade with three due days, or a month or a bimester with one (« %s », %d).', $period, \count($dueDays)));
        }
        foreach ($dueDays as $day) {
            if ($day < 1 || $day > 31) {
                throw new \UnexpectedValueException('A due day is a day of the month.');
            }
        }
    }
}
