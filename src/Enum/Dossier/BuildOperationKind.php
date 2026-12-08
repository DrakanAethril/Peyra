<?php

declare(strict_types=1);

namespace App\Enum\Dossier;

/**
 * The closed catalogue of the operations a chunk `operations` carries (conception § 17.3.4): each is facts only, Peyra
 * computing what follows through the door named in the catalogue. A nature more is a development step.
 */
enum BuildOperationKind: string
{
    case Purchase = 'purchase';
    case PurchaseCredit = 'purchase_credit';
    case Asset = 'asset';
    case Sale = 'sale';
    case SaleCredit = 'sale_credit';
    case CashSales = 'cash_sales';
    case Settlement = 'settlement';
    case Advance = 'advance';
    case Bank = 'bank';
    case Transfer = 'transfer';
    case AssetDisposal = 'asset_disposal';
    case Loan = 'loan';
    case Capital = 'capital';
    case Allocation = 'allocation';
    case DividendsPaid = 'dividends_paid';
    case BadDebt = 'bad_debt';
    case TaxNotice = 'tax_notice';
    case StockCount = 'stock_count';
    case Entry = 'entry';
}
