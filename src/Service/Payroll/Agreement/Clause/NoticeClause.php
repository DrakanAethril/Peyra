<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `notice` (3222): per category and ground, the months of notice by seniority in months; `rule`
 * says how it meets the law's. `retirement`, optional (787, art. 6.2.4.1): the notice of a voluntary departure for
 * retirement when the text writes its own; the resignation's otherwise.
 *
 * @phpstan-type NoticeStep array{fromMonths: int, months: BigDecimal}
 */
final readonly class NoticeClause
{
    /** @param array<string, array{dismissal: list<NoticeStep>, resignation: list<NoticeStep>, retirement: ?list<NoticeStep>}> $byCategory by category code */
    public function __construct(
        public string $rule,
        public array $byCategory,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $steps = static fn (mixed $list): array => array_map(static function (mixed $step): array {
            $step = ClauseValue::map($step);

            return ['fromMonths' => ClauseValue::integer($step['from_months']), 'months' => ClauseValue::decimal($step['months'])];
        }, ClauseValue::list($list));
        $byCategory = [];
        foreach ($fields as $category => $node) {
            if ('rule' === $category) {
                continue;
            }
            $grounds = ClauseValue::map($node);
            $byCategory[$category] = ['dismissal' => $steps($grounds['dismissal']), 'resignation' => $steps($grounds['resignation']), 'retirement' => isset($grounds['retirement']) ? $steps($grounds['retirement']) : null];
        }

        return new self(ClauseValue::text($fields['rule']), $byCategory);
    }
}
