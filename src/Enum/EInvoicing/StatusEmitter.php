<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

/**
 * Who sets a status of an electronic invoice's life cycle (lot 6, step 6.3d): the platform - the
 * simulated one plays the issuer's, the receiver's and the public portal -, the supplier, the buyer,
 * or the teacher who sets a buyer's status by hand in a student's dossier (step 6.3e).
 */
enum StatusEmitter: string
{
    case Platform = 'platform';
    case Supplier = 'supplier';
    case Buyer = 'buyer';
    case Teacher = 'teacher';

    public function label(): string
    {
        return match ($this) {
            self::Platform => 'Plateforme',
            self::Supplier => 'Fournisseur',
            self::Buyer => 'Acheteur',
            self::Teacher => 'Enseignant',
        };
    }
}
