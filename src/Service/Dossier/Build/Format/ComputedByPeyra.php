<?php

declare(strict_types=1);

namespace App\Service\Dossier\Build\Format;

/**
 * What `peyra-dossier/1` has no key for because Peyra computes it (conception § 17.2): the names a model would give a
 * computed amount, refused wherever they appear; the accounts the fiches derive at the opening (§ 17.3.3), refused on a
 * line of the opening balance; and the families of accounts an entry `entry` may not touch (§ 17.2), held by the
 * validator. DossierFormatCatalog's part « Ce que Peyra calcule » cites all three (a test).
 */
final class ComputedByPeyra
{
    /** Keys refused in any object of a document: each carries an amount, a number or a total Peyra computes. */
    public const array KEYS = [
        'total', 'totals', 'total_ht', 'total_tva', 'total_vat', 'total_ttc', 'ht', 'tva', 'ttc', 'amount_ht', 'amount_ttc',
        'vat_amount', 'vat_number', 'net', 'net_pay', 'gross', 'contributions', 'balance', 'solde', 'balances',
        'depreciation', 'accumulated_depreciation', 'net_book_value', 'vnc', 'remaining_capital', 'interest', 'schedule',
        'stock_value', 'result', 'corporate_tax_amount',
    ];

    /**
     * Roots of the accounts the opening derives (§ 17.3.3): fixed assets and their depreciation from the fiches, the
     * stocks of articles bought (31, 32, 37) and their impairment from the opening stock, the collectives from the open
     * invoices, the loans from their schedule, the result of N-1 from its income statement, the social debts from
     * December's payslips. The work in progress and the products (33, 34, 35) are given: Peyra has no production to
     * derive them from.
     */
    public const array OPENING_ROOTS = ['20', '21', '28', '29', '31', '32', '37', '39', '401', '404', '411', '164', '120', '129', '421', '431', '437', '4421'];

    /**
     * Roots of the accounts an `entry` may not touch (§ 17.2): each has its door, which computes what goes there - fixed
     * assets, stocks, the pièces' collectives, payroll, VAT, corporate tax, loans, dotations and reprises, the result,
     * the variation of stocks.
     */
    public const array ENTRY_ROOTS = [
        '20', '21', '28', '29', '3', '401', '411', '416', '419', '421', '431', '437', '4421', '4455', '4456', '4457', '444', '695',
        '164', '68', '78', '120', '129', '603', '713',
    ];

    /**
     * The root of `$roots` that `$account` starts with, or null.
     *
     * @param list<string> $roots
     */
    public static function rootOf(string $account, array $roots): ?string
    {
        foreach ($roots as $root) {
            if (str_starts_with($account, $root)) {
                return $root;
            }
        }

        return null;
    }
}
