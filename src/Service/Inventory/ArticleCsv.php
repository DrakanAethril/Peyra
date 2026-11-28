<?php

declare(strict_types=1);

namespace App\Service\Inventory;

use App\Entity\Inventory\Article;
use App\Service\Shared\Csv\CsvText;
use App\Service\Shared\Export\TableExport;

/**
 * The dossier's articles as a CSV file (review 2.12a, « séance Odoo »), one line each, written like
 * the third parties' and the plan's: UTF-8 with a BOM, `;`, amounts « 1234,56 », `oui`/`non`. What
 * another package imports as products: reference, designation, unit, prices excluding tax, VAT
 * rate, revenue account, whether the stock is followed, its valuation and its minimum.
 */
final class ArticleCsv
{
    public const array HEADER = [
        'reference', 'designation', 'unite', 'prix_achat_ht', 'prix_vente_ht', 'taux_tva',
        'compte_produits', 'suivi_stock', 'valorisation', 'stock_minimum',
    ];

    /** @param list<Article> $articles */
    public static function export(array $articles): string
    {
        $rows = [self::HEADER];
        foreach ($articles as $article) {
            $rows[] = [
                $article->getCode(), $article->getDesignation(), $article->getUnit(),
                null === $article->getPurchasePrice() ? '' : TableExport::csvAmount($article->getPurchasePrice()),
                null === $article->getSalePrice() ? '' : TableExport::csvAmount($article->getSalePrice()),
                str_replace('.', ',', $article->getVatRate() ?? ''),
                $article->getRevenueAccount() ?? '',
                $article->isStockTracked() ? 'oui' : 'non',
                $article->isStockTracked() ? $article->getValuationMethod()->label() : '',
                null === $article->getMinimumStock() ? '' : str_replace('.', ',', (string) $article->getMinimumStock()->strippedOfTrailingZeros()),
            ];
        }

        return CsvText::write($rows);
    }
}
