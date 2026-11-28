<?php

declare(strict_types=1);

namespace App\Tests\Service\Inventory;

use App\Entity\Dossier\Dossier;
use App\Entity\Inventory\Article;
use App\Enum\Inventory\StockValuationMethod;
use App\Service\Inventory\ArticleCsv;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/** The articles' CSV (review 2.12a, séance Odoo): one line each, amounts « 1234,56 », rates and quantities with a comma. */
final class ArticleCsvTest extends TestCase
{
    public function testEachArticleIsOneLine(): void
    {
        $dossier = (new \ReflectionClass(Dossier::class))->newInstanceWithoutConstructor();
        $window = new Article($dossier, 'PF001');
        $window->describe('PF001', 'Fenêtre chêne 2 vantaux', 'pièce', Money::cents(98_000), '20', '701000', true, Money::cents(61_250), StockValuationMethod::WeightedAverage, BigDecimal::of('2.500'));
        $carriage = new Article($dossier, 'DV001');
        $carriage->describe('DV001', 'Port', 'forfait', Money::cents(8_500), '5.5', '708500', false);

        $lines = explode("\r\n", trim(ltrim(ArticleCsv::export([$window, $carriage]), "\u{FEFF}")));
        self::assertSame('reference;designation;unite;prix_achat_ht;prix_vente_ht;taux_tva;compte_produits;suivi_stock;valorisation;stock_minimum', $lines[0]);
        self::assertSame('PF001;Fenêtre chêne 2 vantaux;pièce;612,50;980,00;20;701000;oui;'.StockValuationMethod::WeightedAverage->label().';2,5', $lines[1]);
        self::assertSame('DV001;Port;forfait;;85,00;5,5;708500;non;;', $lines[2]);
    }
}
