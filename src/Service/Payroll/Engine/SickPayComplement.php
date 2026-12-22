<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Service\Shared\Money;

/**
 * The gross complement a guarantee of the net gives the conventional sick pay of a payslip (step 9B.4,
 * PayslipNetGuarantee): the amount the rubrique pays in place of hours × rate less the daily allowances, and how it was
 * found - null while it is still being looked for.
 */
final readonly class SickPayComplement
{
    public function __construct(public Money $amount, public ?string $formula = null, public ?string $note = null)
    {
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException('A complement is not negative.');
        }
    }
}
