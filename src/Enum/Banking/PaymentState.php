<?php

declare(strict_types=1);

namespace App\Enum\Banking;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * Where a payment stands, read from it, never stored (Payment::state()): a cheque received waits
 * for its remittance to the bank, a bill sits in the portfolio until it is remitted for collection
 * or for discount, then may come back unpaid (« impayé », review 2.12a); a supplier's bill waits
 * until the bank pays it at its due date; anything else is simply recorded.
 */
enum PaymentState: string implements HasBadge
{
    case Recorded = 'recorded';
    case ToDeposit = 'to_deposit';
    case Deposited = 'deposited';
    case InPortfolio = 'in_portfolio';
    case AtCollection = 'at_collection';
    case Discounted = 'discounted';
    case ToPay = 'to_pay';
    case PaidAtDue = 'paid_at_due';
    case Dishonoured = 'dishonoured';

    public function label(): string
    {
        return match ($this) {
            self::Recorded => 'Enregistré',
            self::ToDeposit => 'À remettre',
            self::Deposited => 'Remis en banque',
            self::InPortfolio => 'En portefeuille',
            self::AtCollection => 'À l’encaissement',
            self::Discounted => 'Escompté',
            self::ToPay => 'À payer à l’échéance',
            self::PaidAtDue => 'Payé à l’échéance',
            self::Dishonoured => 'Impayé',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::ToDeposit, self::InPortfolio, self::ToPay => BadgeTone::Warning,
            self::AtCollection => BadgeTone::Info,
            self::Dishonoured => BadgeTone::Danger,
            self::Recorded, self::Deposited, self::Discounted, self::PaidAtDue => BadgeTone::Neutral,
        };
    }
}
