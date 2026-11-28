<?php

declare(strict_types=1);

namespace App\Enum\Analytics;

/**
 * The amounts a budget's cash step takes month by month (lot 5, step 5.3): what is collected or paid
 * of the opening balance sheet, the charges that are neither sales nor materials, the loan and what
 * it costs. Charges are typed excluding VAT; only the external charges bear it.
 */
enum BudgetCashLine: string
{
    case Receivables = 'receivables';
    case Payables = 'payables';
    case Liabilities = 'liabilities';
    case External = 'external';
    case Personnel = 'personnel';
    case Depreciation = 'depreciation';
    case Loan = 'loan';
    case Repayment = 'repayment';
    case Interest = 'interest';

    public function label(): string
    {
        return match ($this) {
            self::Receivables => 'Encaissement des créances clients d’ouverture',
            self::Payables => 'Paiement des dettes fournisseurs d’ouverture',
            self::Liabilities => 'Paiement des dettes fiscales et sociales d’ouverture',
            self::External => 'Charges externes HT (soumises à TVA, payées dans le mois)',
            self::Personnel => 'Charges de personnel (payées dans le mois)',
            self::Depreciation => 'Dotations aux amortissements de l’existant',
            self::Loan => 'Emprunt nouveau (encaissé)',
            self::Repayment => 'Remboursement d’emprunt (capital)',
            self::Interest => 'Intérêts d’emprunt',
        };
    }
}
