<?php

declare(strict_types=1);

namespace App\Service\Payroll\Engine;

use App\Service\Shared\Money;

/**
 * What the cap at the net takes off the conventional sick pay of a payslip (step 9A.9b, PayslipSickPayCap): the amount,
 * taken from the conventional rubriques in the plan's order, and the sentence their explanation adds - null while the
 * cap is still being searched.
 */
final readonly class SickPayCut
{
    public function __construct(public Money $amount, public ?string $note = null)
    {
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException('What the cap takes off is not negative.');
        }
    }
}
