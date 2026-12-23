<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use Brick\Math\BigDecimal;

/**
 * `health` (1486): a branch scheme whose contribution was not read (`contribution: null`) - the dossier's own contract
 * gives it - and the least share the employer pays. The payslip's « Contrôles » compare it (AgreementSchemes).
 */
final readonly class HealthClause
{
    /** @param BigDecimal $employerMinimum a fraction: 0.50 for 50 % */
    public function __construct(public BigDecimal $employerMinimum)
    {
    }

    public static function read(mixed $value): self
    {
        return new self(ClauseValue::rate(ClauseValue::map($value)['employer_percent_min']));
    }
}
