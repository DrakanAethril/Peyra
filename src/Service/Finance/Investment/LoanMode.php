<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

/** How a loan is repaid (lot 3 inventory, lot 5 financing). */
enum LoanMode: string
{
    case Annuity = 'annuity';
    case Constant = 'constant';

    public function label(): string
    {
        return match ($this) {
            self::Annuity => 'Annuités constantes',
            self::Constant => 'Amortissement constant',
        };
    }
}
