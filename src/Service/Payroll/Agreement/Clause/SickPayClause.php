<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `sick_pay` (3222): base `gross` over twelve rolling months; per category, a waiting period, an
 * optional cap of days over twelve months, and bands of seniority each giving its periods.
 *
 * @phpstan-type SickPayPeriod array{days: int, rate: BigDecimal}
 * @phpstan-type SickPayBand array{fromYears: int, toYears: int|null, periods: list<SickPayPeriod>}
 * @phpstan-type SickPayCategory array{carenceDays: int, capDays12Months: int|null, bands: list<SickPayBand>}
 */
final readonly class SickPayClause
{
    /**
     * @param list<string>                   $deduct     « ijss », « provident »
     * @param array<string, SickPayCategory> $byCategory by category code; a rate is a fraction (1 for 100 %)
     */
    public function __construct(
        public int $seniorityMonths,
        public string $base,
        public array $deduct,
        public int $rollingMonths,
        public array $byCategory,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $byCategory = [];
        foreach (ClauseValue::map($fields['by_category']) as $category => $node) {
            $terms = ClauseValue::map($node);
            $byCategory[$category] = [
                'carenceDays' => ClauseValue::integer($terms['carence_days']),
                'capDays12Months' => isset($terms['cap_days_12_months']) ? ClauseValue::integer($terms['cap_days_12_months']) : null,
                'bands' => array_map(static function (mixed $band): array {
                    $band = ClauseValue::map($band);

                    return [
                        'fromYears' => ClauseValue::integer($band['from_years']),
                        'toYears' => null === $band['to_years'] ? null : ClauseValue::integer($band['to_years']),
                        'periods' => array_map(static function (mixed $period): array {
                            $period = ClauseValue::map($period);

                            return ['days' => ClauseValue::integer($period['days']), 'rate' => ClauseValue::rate($period['rate'])];
                        }, ClauseValue::list($band['periods'])),
                    ];
                }, ClauseValue::list($terms['bands'])),
            ];
        }

        return new self(
            ClauseValue::integer($fields['seniority_months']),
            ClauseValue::text($fields['base']),
            ClauseValue::texts($fields['deduct']),
            ClauseValue::integer($fields['rolling_months']),
            $byCategory,
        );
    }
}
