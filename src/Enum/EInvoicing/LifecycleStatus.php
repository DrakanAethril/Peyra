<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

use App\Enum\Shared\BadgeTone;
use App\Enum\Shared\HasBadge;

/**
 * The fourteen statuses of an electronic invoice's life cycle (lot 6, step 6.3d; specifications
 * externes v3.2, § 3.6.4): their label, whether they are mandatory - transmitted to the
 * administration: 200, 210, 212, 213 -, and who sets them. Their definitions, the transitions the
 * simulated platform admits and the motives are data, `config/einvoicing/lifecycle.yaml`
 * (LifecycleCodes), which LifecycleCodesTest holds equal to this enum.
 */
enum LifecycleStatus: int implements HasBadge
{
    case Deposited = 200;
    case Issued = 201;
    case Received = 202;
    case MadeAvailable = 203;
    case TakenOver = 204;
    case Approved = 205;
    case PartlyApproved = 206;
    case Disputed = 207;
    case Suspended = 208;
    case Completed = 209;
    case Refused = 210;
    case PaymentSent = 211;
    case Collected = 212;
    case Rejected = 213;

    public function label(): string
    {
        return match ($this) {
            self::Deposited => 'Déposée',
            self::Issued => 'Émise par la plateforme',
            self::Received => 'Reçue par la plateforme',
            self::MadeAvailable => 'Mise à disposition',
            self::TakenOver => 'Prise en charge',
            self::Approved => 'Approuvée',
            self::PartlyApproved => 'Approuvée partiellement',
            self::Disputed => 'En litige',
            self::Suspended => 'Suspendue',
            self::Completed => 'Complétée',
            self::Refused => 'Refusée',
            self::PaymentSent => 'Paiement transmis',
            self::Collected => 'Encaissée',
            self::Rejected => 'Rejetée',
        };
    }

    /** Transmitted to the administration (the four « obligatoires »). */
    public function isMandatory(): bool
    {
        return \in_array($this, [self::Deposited, self::Refused, self::Collected, self::Rejected], true);
    }

    /** Who sets it, as the norm says (a teacher may set a buyer's by hand: the status row says so). */
    public function emitter(): StatusEmitter
    {
        return match ($this) {
            self::Deposited, self::Issued, self::Received, self::MadeAvailable, self::Rejected => StatusEmitter::Platform,
            self::Completed, self::Collected => StatusEmitter::Supplier,
            default => StatusEmitter::Buyer,
        };
    }

    public function badgeTone(): BadgeTone
    {
        return match ($this) {
            self::Refused, self::Rejected => BadgeTone::Danger,
            self::Disputed, self::Suspended => BadgeTone::Warning,
            self::Approved, self::PartlyApproved, self::PaymentSent, self::Collected => BadgeTone::Success,
            default => BadgeTone::Info,
        };
    }
}
