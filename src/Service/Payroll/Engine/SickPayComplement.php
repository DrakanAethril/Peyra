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
    /**
     * @param list<string>       $notes
     * @param PayslipSource|null $source the law's when its floor is what is paid; null, the clause's stays
     */
    public function __construct(public Money $amount, public ?string $formula = null, public array $notes = [], public ?PayslipSource $source = null)
    {
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException('A complement is not negative.');
        }
    }
}
