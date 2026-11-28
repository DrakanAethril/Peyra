<?php

declare(strict_types=1);

namespace App\Enum\Tax;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/** Where an obligation of the fiscal calendar stands at the dossier's date (step 3.2; design-ux.md § 3.2 « Échéancier fiscal »). */
enum FiscalDeadlineState: string implements HasBadge
{
    /** The period is not over: nothing to file yet. */
    case Upcoming = 'upcoming';
    case ToFile = 'to_file';
    /** To file, the deadline within FiscalCalendar::NEAR_DAYS. */
    case Near = 'near';
    /** The deadline passed and nothing was filed. */
    case Late = 'late';
    /** Filed, the VAT due not paid yet, the deadline not passed. */
    case ToPay = 'to_pay';
    case PaymentLate = 'payment_late';
    /** Filed, and paid or nothing to pay. */
    case Done = 'done';

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => 'À venir',
            self::ToFile => 'À déposer',
            self::Near => 'Échéance proche',
            self::Late => 'En retard',
            self::ToPay => 'À payer',
            self::PaymentLate => 'Paiement en retard',
            self::Done => 'Faite',
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Upcoming => BadgeTone::Neutral,
            self::ToFile, self::ToPay => BadgeTone::Info,
            self::Near => BadgeTone::Warning,
            self::Late, self::PaymentLate => BadgeTone::Danger,
            self::Done => BadgeTone::Success,
        };
    }

    /** An alert of the portal and of the calendar: late, or the deadline near. */
    public function isAlert(): bool
    {
        return \in_array($this, [self::Near, self::Late, self::PaymentLate], true);
    }
}
