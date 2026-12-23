<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `holiday_bonus`, form `percent_of_leave_pay`: a rate of the paid leave pay, paid with the leave taken (3222) or on all
 * leave pay, the compensatory indemnity of an employee who leaves included (1486).
 */
final readonly class HolidayBonusClause
{
    public const string LEAVE_TAKEN = 'leave_taken';
    public const string ALL_LEAVE_PAY = 'all_leave_pay';

    /** @param BigDecimal $rate a fraction: 0.20 for 20 % */
    public function __construct(
        public string $form,
        public BigDecimal $rate,
        public string $paidWith,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(ClauseValue::text($fields['form']), ClauseValue::rate($fields['rate']), ClauseValue::text($fields['paid_with']));
    }
}
