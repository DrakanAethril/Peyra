<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

/**
 * What a transmission of the e-reporting carries (lot 6, steps 6.3h and 6.3i; specifications externes v3.2,
 * G6.29): the transactions outside the electronic invoice - private customers aggregated by day, professionals
 * established abroad invoice by invoice -, or the payments of the invoices whose VAT is due on receipt, never
 * both in one transmission. Its value is the segment of the screens' addresses; each has its periods (dated value
 * regulatoryKey()).
 */
enum EReportingKind: string
{
    case Transactions = 'transactions';
    case Payments = 'payments';

    public function label(): string
    {
        return match ($this) {
            self::Transactions => 'Transactions',
            self::Payments => 'Paiements',
        };
    }

    /** « données de transaction », « données de paiement ». */
    public function data(): string
    {
        return match ($this) {
            self::Transactions => 'données de transaction',
            self::Payments => 'données de paiement',
        };
    }

    /** The dated value of its periods and deadlines by VAT regime. */
    public function regulatoryKey(): string
    {
        return match ($this) {
            self::Transactions => 'fiscal.ereporting.transactions',
            self::Payments => 'fiscal.ereporting.payments',
        };
    }
}
