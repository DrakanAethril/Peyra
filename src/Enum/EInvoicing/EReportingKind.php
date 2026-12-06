<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

/**
 * What a transmission of the e-reporting carries (lot 6, step 6.3h; specifications externes v3.2, G6.29):
 * the transactions outside the electronic invoice - private customers aggregated by day, professionals
 * established abroad invoice by invoice -, never mixed with the payments in one transmission. Its value is
 * the segment of the screens' addresses.
 */
enum EReportingKind: string
{
    case Transactions = 'transactions';

    public function label(): string
    {
        return match ($this) {
            self::Transactions => 'Transactions',
        };
    }
}
