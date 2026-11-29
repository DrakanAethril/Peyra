<?php

declare(strict_types=1);

namespace App\Enum\Banking;

/**
 * What a bill of exchange (« effet », a LCR) was handed to the bank for (step 2.6b): a customer's
 * collected at its due date, or discounted at once against the bank's charges; a supplier's bill
 * (« effet à payer », review 2.12a) paid by the bank at its due date.
 */
enum BillRemittance: string
{
    case Collection = 'collection';
    case Discount = 'discount';
    case Payment = 'payment';

    public function label(): string
    {
        return match ($this) {
            self::Collection => 'Remis à l’encaissement',
            self::Discount => 'Remis à l’escompte',
            self::Payment => 'Payé à l’échéance',
        };
    }
}
