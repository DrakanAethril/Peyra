<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

/**
 * `trial_period` (3222): per category, the months of the trial period and of its one renewal; the last coefficient it
 * holds for, when the text sets it by coefficient (787). A category whose text gives one duration per range of
 * coefficients (1486) is in `$rangesByCategory` instead.
 *
 * @phpstan-type TrialRange array{months: int, renewalMonths: int, fromCoefficient: ?int, untilCoefficient: ?int}
 */
final readonly class TrialPeriodClause
{
    /**
     * @param array<string, array{months: int, renewalMonths: int, untilCoefficient?: int}> $byCategory       by category code
     * @param array<string, list<TrialRange>>                                               $rangesByCategory by category code, increasing
     */
    public function __construct(public array $byCategory, public array $rangesByCategory = [])
    {
    }

    public static function read(mixed $value): self
    {
        $byCategory = [];
        $ranges = [];
        foreach (ClauseValue::map($value) as $category => $node) {
            if (\is_array($node) && array_is_list($node)) {
                $ranges[$category] = array_map(static function (mixed $range): array {
                    $range = ClauseValue::map($range);

                    return [
                        'months' => ClauseValue::integer($range['months']),
                        'renewalMonths' => ClauseValue::integer($range['renewal_months']),
                        'fromCoefficient' => isset($range['from_coefficient']) ? ClauseValue::integer($range['from_coefficient']) : null,
                        'untilCoefficient' => isset($range['until_coefficient']) ? ClauseValue::integer($range['until_coefficient']) : null,
                    ];
                }, $node);
                continue;
            }
            $terms = ClauseValue::map($node);
            $byCategory[$category] = ['months' => ClauseValue::integer($terms['months']), 'renewalMonths' => ClauseValue::integer($terms['renewal_months'])]
                + (isset($terms['until_coefficient']) ? ['untilCoefficient' => ClauseValue::integer($terms['until_coefficient'])] : []);
        }

        return new self($byCategory, $ranges);
    }
}
