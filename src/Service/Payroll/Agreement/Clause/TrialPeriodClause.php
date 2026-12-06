<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

/** `trial_period` (3222): per category, the months of the trial period and of its one renewal. */
final readonly class TrialPeriodClause
{
    /** @param array<string, array{months: int, renewalMonths: int}> $byCategory by category code */
    public function __construct(public array $byCategory)
    {
    }

    public static function read(mixed $value): self
    {
        return new self(array_map(static function (mixed $node): array {
            $terms = ClauseValue::map($node);

            return ['months' => ClauseValue::integer($terms['months']), 'renewalMonths' => ClauseValue::integer($terms['renewal_months'])];
        }, ClauseValue::map($value)));
    }
}
