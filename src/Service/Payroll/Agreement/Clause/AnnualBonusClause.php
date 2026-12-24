<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `annual_bonus`, `month_of_base` (2216, art. 3.6 and 6.4.3): paid on the payslip of the month of payment to whoever has the
 * seniority and a contract in force, a rate of the base pay of the month of reference - for a part-time employee on the average
 * hours of their contract over the twelve months before the payment -, or a twelfth of the base pay of those twelve months when
 * the absences the text does not leave aside go beyond so many days. Out of the tenth of the paid leave.
 */
final readonly class AnnualBonusClause
{
    public const string MONTH_OF_BASE = 'month_of_base';
    public const string TWELFTH_OF_BASE_PAY = 'twelfth_of_base_pay_12_months';
    public const string AVERAGE_CONTRACT_HOURS = 'average_contract_hours_12_months';

    public function __construct(
        /** A fraction: 1 for 100 %. */
        public BigDecimal $rate,
        public int $referenceMonth,
        public int $paymentMonth,
        public int $seniorityMonths,
        public int $neutralDays,
    ) {
    }

    public static function read(mixed $value): self
    {
        $fields = ClauseValue::map($value);

        return new self(
            ClauseValue::rate($fields['rate']),
            ClauseValue::integer($fields['reference_month']),
            ClauseValue::integer($fields['payment_month']),
            ClauseValue::integer($fields['seniority_months']),
            ClauseValue::integer(ClauseValue::map($fields['absences'])['neutral_days_per_year']),
        );
    }
}
