<?php

declare(strict_types=1);

namespace App\Enum\EInvoicing;

/**
 * The category of the operation an invoice bills (lot 6, step 6.3a): one of the four new mentions of
 * the e-invoicing reform - deliveries of goods, services, or both (FAQ DGFiP « Je découvre la
 * facturation électronique », 3.4). Its code is the letter of the billing frame (BT-23: B1, S1, M1…)
 * the XML will carry (step 6.3b). Proposed on a sales draft by OperationCategories, frozen at its
 * validation.
 */
enum OperationCategory: string
{
    case Goods = 'goods';
    case Services = 'services';
    case Both = 'both';

    /** The mention printed on the invoice. */
    public function label(): string
    {
        return match ($this) {
            self::Goods => 'Livraison de biens',
            self::Services => 'Prestation de services',
            self::Both => 'Livraison de biens et prestation de services',
        };
    }

    /** The letter of its billing frame: B, S or M. */
    public function code(): string
    {
        return match ($this) {
            self::Goods => 'B',
            self::Services => 'S',
            self::Both => 'M',
        };
    }
}
