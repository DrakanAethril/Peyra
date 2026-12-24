<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `notice` (3222): per category and ground, the months of notice - or its calendar days (1979), one of the two - by seniority in months; `rule`
 * says how it meets the law's. `retirement`, optional (787, art. 6.2.4.1): the notice of a voluntary departure for
 * retirement when the text writes its own; the resignation's otherwise. `from_coefficient`, optional (1486, art. 4.2):
 * from that coefficient on, a dismissal or a resignation has that notice whatever the seniority. `mandatory_retirement`,
 * optional (1486, art. 4.6): from that age on, a mise à la retraite has that notice; the dismissal's otherwise.
 *
 * @phpstan-type NoticeStep array{fromMonths: int, months: ?BigDecimal, days: ?int}
 */
final readonly class NoticeClause
{
    /**
     * @param array<string, array{dismissal: list<NoticeStep>, resignation: list<NoticeStep>, retirement: ?list<NoticeStep>}> $byCategory      by category code
     * @param array<string, array{coefficient: int, months: BigDecimal}>                                                      $fromCoefficient by category code
     * @param array<string, array{age: int, months: BigDecimal}> $mandatoryRetirement by category code
     */
    public function __construct(
        public string $rule,
        public array $byCategory,
        public array $fromCoefficient = [],
        public array $mandatoryRetirement = [],
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $steps = static fn (mixed $list): array => array_map(static function (mixed $step): array {
            $step = ClauseValue::map($step);

            return ['fromMonths' => ClauseValue::integer($step['from_months']), 'months' => isset($step['months']) ? ClauseValue::decimal($step['months']) : null, 'days' => isset($step['days']) ? ClauseValue::integer($step['days']) : null];
        }, ClauseValue::list($list));
        $byCategory = [];
        $fromCoefficient = [];
        $mandatoryRetirement = [];
        foreach ($fields as $category => $node) {
            if ('rule' === $category) {
                continue;
            }
            $grounds = ClauseValue::map($node);
            $byCategory[$category] = ['dismissal' => $steps($grounds['dismissal']), 'resignation' => $steps($grounds['resignation']), 'retirement' => isset($grounds['retirement']) ? $steps($grounds['retirement']) : null];
            if (isset($grounds['from_coefficient'])) {
                $threshold = ClauseValue::map($grounds['from_coefficient']);
                $fromCoefficient[$category] = ['coefficient' => ClauseValue::integer($threshold['coefficient']), 'months' => ClauseValue::decimal($threshold['months'])];
            }
            if (isset($grounds['mandatory_retirement'])) {
                $threshold = ClauseValue::map($grounds['mandatory_retirement']);
                $mandatoryRetirement[$category] = ['age' => ClauseValue::integer($threshold['from_age']), 'months' => ClauseValue::decimal($threshold['months'])];
            }
        }

        return new self(ClauseValue::text($fields['rule']), $byCategory, $fromCoefficient, $mandatoryRetirement);
    }
}
