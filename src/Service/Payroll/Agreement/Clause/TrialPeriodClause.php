<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

/** `trial_period` (3222): per category, the months of the trial period and of its one renewal; the last coefficient it holds for, when the text sets it by coefficient (787). */
final readonly class TrialPeriodClause
{
    /** @param array<string, array{months: int, renewalMonths: int, untilCoefficient?: int}> $byCategory by category code */
    public function __construct(public array $byCategory)
    {
    }

    public static function read(mixed $value): self
    {
        return new self(array_map(static function (mixed $node): array {
            $terms = ClauseValue::map($node);

            return ['months' => ClauseValue::integer($terms['months']), 'renewalMonths' => ClauseValue::integer($terms['renewal_months'])]
                + (isset($terms['until_coefficient']) ? ['untilCoefficient' => ClauseValue::integer($terms['until_coefficient'])] : []);
        }, ClauseValue::map($value)));
    }
}
