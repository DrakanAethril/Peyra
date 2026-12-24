<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * `paid_break` (2216, art. 5.2.1): a paid break of 5 % of the time of effective work, which it is not itself - no overtime, no
 * SMIC of reference. The hours of a month are rounded to the hundredth: 7.58 for 151.67, as the grid writes them.
 */
final readonly class PaidBreakClause
{
    public const string PERCENT_OF_HOURS = 'percent_of_hours';

    public function __construct(/** A fraction: 0.05. */ public BigDecimal $rate)
    {
    }

    public static function read(mixed $value): self
    {
        return new self(ClauseValue::rate(ClauseValue::map($value)['rate']));
    }

    public function hoursOf(BigDecimal|string $workedHours): BigDecimal
    {
        return BigDecimal::of($workedHours)->multipliedBy($this->rate)->toScale(2, RoundingMode::HalfUp);
    }
}
