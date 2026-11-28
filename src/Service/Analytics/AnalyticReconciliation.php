<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Service\Shared\Money;

/**
 * The reconciliation of an axis's analytic accounting with the general accounting (lot 5, step
 * 5.1), a pure function that writes every step of its calculation - the tool computes and shows
 * the computation:
 *
 * - charges incorporated into the costs = general charges − non-incorporable + differences of
 *   incorporation + charges supplétives, against what the sections hold; the gap is the
 *   incorporable charges nobody ventilated;
 * - products incorporated = general products − non-incorporable, against the sections' products;
 * - the general result found again from the analytic one: + non-incorporable products
 *   − non-incorporable charges + charges supplétives ± differences + what is not ventilated, which
 *   always equals the general accounting's products less its charges (the control line).
 */
final class AnalyticReconciliation
{
    /** @return array{charges: list<ReconciliationRow>, products: list<ReconciliationRow>, result: list<ReconciliationRow>, control: Money} */
    public static function compute(ReconciliationFigures $f): array
    {
        $incorporated = $f->charges->minus($f->nonIncorporableCharges)->plus($f->differences)->plus($f->supplementary);
        $sectionCharges = $f->ventilatedCharges->plus($f->reallocations)->plus($f->differences)->plus($f->supplementary);
        $unventilatedCharges = $incorporated->minus($sectionCharges);
        $incorporatedProducts = $f->products->minus($f->nonIncorporableProducts);
        $unventilatedProducts = $incorporatedProducts->minus($f->ventilatedProducts);
        $analyticResult = $f->ventilatedProducts->minus($sectionCharges);
        $generalResult = $analyticResult->plus($f->nonIncorporableProducts)->minus($f->nonIncorporableCharges)
            ->plus($f->supplementary)->plus($f->differences)->plus($unventilatedProducts)->minus($unventilatedCharges);

        return [
            'charges' => [
                new ReconciliationRow('A', 'Charges de la comptabilité générale', $f->charges, 'comptes 6, débit − crédit'),
                new ReconciliationRow('B', 'Charges non incorporables', $f->nonIncorporableCharges, 'comptes 6 marqués « non incorporable »'),
                new ReconciliationRow('C', 'Différences d’incorporation', $f->differences, 'opérations analytiques de l’axe (+ ajoutées, − retirées)'),
                new ReconciliationRow('D', 'Charges supplétives', $f->supplementary, 'opérations analytiques de l’axe'),
                new ReconciliationRow('E', 'Charges incorporées aux coûts', $incorporated, 'A − B + C + D', true),
                new ReconciliationRow('F', 'Charges des sections', $sectionCharges, 'ventilations des lignes de classe 6 + reventilations (net nul) + C + D'),
                new ReconciliationRow('G', 'Charges incorporables non ventilées', $unventilatedCharges, 'E − F', true),
            ],
            'products' => [
                new ReconciliationRow('H', 'Produits de la comptabilité générale', $f->products, 'comptes 7, crédit − débit'),
                new ReconciliationRow('I', 'Produits non incorporables', $f->nonIncorporableProducts, 'comptes 7 marqués « non incorporable »'),
                new ReconciliationRow('J', 'Produits incorporés', $incorporatedProducts, 'H − I', true),
                new ReconciliationRow('K', 'Produits des sections', $f->ventilatedProducts, 'ventilations des lignes de classe 7'),
                new ReconciliationRow('L', 'Produits non ventilés', $unventilatedProducts, 'J − K', true),
            ],
            'result' => [
                new ReconciliationRow('M', 'Résultat analytique', $analyticResult, 'K − F'),
                new ReconciliationRow('N', 'Résultat de la comptabilité générale', $generalResult, 'M + I − B + D + C + L − G', true),
            ],
            'control' => $f->products->minus($f->charges),
        ];
    }

    /** Whether the reconciliation holds: the result found again equals H − A (always, unless a figure was read wrong). */
    public static function holds(ReconciliationFigures $figures): bool
    {
        $table = self::compute($figures);
        $result = end($table['result']);

        return false !== $result && $result->amount->equals($table['control']);
    }
}
