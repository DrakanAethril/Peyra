<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `public_holidays`: the premium of a public holiday worked, when it applies, and whether it adds to overtime (3222, 1486);
 * or, without a premium, so many days guaranteed a year from a seniority (1979, avenant n° 6, art. 6), which PublicHolidayRights
 * turns into what an employee may ask of a holiday.
 *
 * @phpstan-type GuaranteedDays array{seniorityMonths: int, seasonalSeniorityMonths: int, daysBesidesMayFirst: int, days: int, settledWithinMonths: int, guaranteed: array{ifWorked: string, onRestDay: string}, ordinary: array{ifWorked: string, onRestDay: string}}
 */
final readonly class PublicHolidaysClause
{
    /**
     * @param BigDecimal|null     $workedPremiumRate a fraction: 1 for 100 %; null with guaranteed days
     * @param list<string>        $appliesTo
     * @param GuaranteedDays|null $guaranteed
     */
    public function __construct(
        public ?BigDecimal $workedPremiumRate,
        public array $appliesTo,
        public bool $cumulativeWithOvertime,
        public ?array $guaranteed = null,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        if (isset($fields['guaranteed_days'])) {
            $rights = static function (mixed $node): array {
                $rights = ClauseValue::map($node);

                return ['ifWorked' => ClauseValue::text($rights['if_worked']), 'onRestDay' => ClauseValue::text($rights['on_rest_day'])];
            };

            return new self(null, [], false, [
                'seniorityMonths' => ClauseValue::integer($fields['seniority_months']),
                'seasonalSeniorityMonths' => ClauseValue::integer(ClauseValue::map($fields['seasonal'])['seniority_months']),
                'daysBesidesMayFirst' => ClauseValue::integer($fields['days_besides_may_first']),
                'days' => ClauseValue::integer($fields['guaranteed_days']),
                'settledWithinMonths' => ClauseValue::integer($fields['settled_within_months']),
                'guaranteed' => $rights($fields['guaranteed']),
                'ordinary' => $rights($fields['ordinary']),
            ]);
        }

        return new self(ClauseValue::rate($fields['worked_premium_rate']), ClauseValue::texts($fields['applies_to']), ClauseValue::boolean($fields['cumulative_with_overtime']));
    }
}
