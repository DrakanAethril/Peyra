<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Regulatory\RegulatorySnapshot;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * `meal_benefit` (1979, art. 35; Code du travail, D3231-10 and D3231-13): the employer feeds the staff present at meal times
 * or pays them an indemnity of the same value; a meal is worth so many times a regulatory value, one for a short day and more
 * for a longer one. Step 9D.3: two rubriques read it, the benefit in kind (1411, taken back off the net) and the
 * indemnity paid instead (1420, path INDEMNITY); MealProposal proposes the number of meals of the month.
 */
final readonly class MealBenefitClause
{
    public const string MINIMUM_GARANTI = 'social.minimum_garanti';
    /** The path of a rubrique that pays the indemnity; the benefit in kind has none. */
    public const string INDEMNITY = 'compensatory_indemnity';

    public function __construct(
        public string $valueKey,
        public int $multiple,
        public bool $fedOrCompensated,
        public bool $indemnitySubject,
        /** The hours of a day up to which it is a short one. */
        public BigDecimal $shortDayHours,
        public int $shortDayMeals,
        public int $longDayMeals,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);
        $valuation = ClauseValue::map($fields['valuation']);
        [$short, $long] = array_map(ClauseValue::map(...), ClauseValue::list($fields['meals_per_day']));

        return new self(
            ClauseValue::text($valuation['regulatory_key']),
            ClauseValue::integer($valuation['multiple']),
            ClauseValue::boolean($fields['fed_or_compensated']),
            ClauseValue::boolean(ClauseValue::map($fields['compensatory_indemnity'])['subject_to_contributions']),
            ClauseValue::decimal($short['max_daily_hours']),
            ClauseValue::integer($short['meals']),
            ClauseValue::integer($long['meals']),
        );
    }

    /** The meals of a day of that many hours. */
    public function mealsOf(BigDecimal $dailyHours): int
    {
        return $dailyHours->isGreaterThan($this->shortDayHours) ? $this->longDayMeals : $this->shortDayMeals;
    }

    /** What one meal is worth on that day; null before the first value of the catalogue. */
    public function mealValue(RegulatorySnapshot $snapshot): ?Money
    {
        return $snapshot->has($this->valueKey) ? Money::euros($snapshot->decimal($this->valueKey)->multipliedBy($this->multiple), RoundingMode::HalfUp) : null;
    }
}
