<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The tables of a budget's steps 4 to 7 as spreadsheet tables (lot 5: every result exports), each
 * with its calculation. `$shown` gives what a cell displays: the tool's figure, or - a table « à
 * remplir » - what the student typed (null: nothing yet).
 */
final class BudgetFinanceReports
{
    /** @param \Closure(string, Money): ?Money $shown */
    public static function cash(string $name, CashResult $result, \Closure $shown): ExportTable
    {
        $months = self::months($result->input->months);
        if ('investments' === $name) {
            $table = new ExportTable('Budget des investissements', [
                new Column('Investissement', width: 30),
                new Column('Mois', width: 10),
                new Column('Montant HT', ColumnKind::Amount, 14),
                new Column('TVA', ColumnKind::Amount, 14),
                new Column('Décaissé TTC', ColumnKind::Amount, 14),
                new Column('Durée (ans)', width: 10),
                new Column('Dotation mensuelle', ColumnKind::Amount, 14),
                new Column('Dotations du budget', ColumnKind::Amount, 14),
            ]);
            foreach ($result->investments as $i => $plan) {
                $table->add([$plan->investment->label, FrenchFormat::period($result->input->months[$plan->investment->month]), $plan->investment->amount, $shown('invest.'.$i.'.vat', $plan->vat), $plan->paid, (string) $plan->investment->years, $shown('invest.'.$i.'.monthly', $plan->monthly), $plan->depreciationTotal()]);
            }

            return $table;
        }
        if ('vat' === $name) {
            $table = new ExportTable('Budget de TVA', [new Column('Ligne', width: 36), ...$months]);
            $table->add(['TVA collectée (ventes × '.FrenchFormat::number($result->input->vatRate).' %)', ...self::cells($shown, 'vat.collected', $result->vat['collected'])]);
            $table->add(['− TVA déductible sur achats de matières', ...$result->vat['purchases']]);
            $table->add(['− TVA déductible sur charges externes', ...$result->vat['external']]);
            $table->add(['− TVA déductible sur investissements', ...$result->vat['investments']]);
            $table->add(['= TVA déductible', ...self::cells($shown, 'vat.deductible', $result->vat['deductible'])]);
            $table->add(['− Crédit reporté du mois précédent', ...$result->vat['carried']]);
            $table->add(['= TVA due (payée le mois suivant)', ...self::cells($shown, 'vat.due', $result->vat['due'])]);
            $table->add(['Crédit à reporter', ...$result->vat['credit']]);
            $table->add(['TVA décaissée dans le mois', ...$result->vat['paid']]);

            return $table;
        }
        $table = new ExportTable('Budget de trésorerie', [new Column('Ligne', width: 36), ...$months, new Column('Total', ColumnKind::Amount, 14)]);
        $table->add(['Trésorerie en début de mois', ...$result->openingCash, null]);
        foreach (CashResult::RECEIPTS as $line => $label) {
            $table->add([$label, ...$result->receipts[$line], Money::sum($result->receipts[$line])]);
        }
        $table->add(['Total des encaissements', ...self::cells($shown, 'cash.receipts', $result->receipts['total']), Money::sum($result->receipts['total'])]);
        foreach (CashResult::PAYMENTS as $line => $label) {
            $table->add([$label, ...$result->payments[$line], Money::sum($result->payments[$line])]);
        }
        $table->add(['Total des décaissements', ...self::cells($shown, 'cash.payments', $result->payments['total']), Money::sum($result->payments['total'])]);
        $table->add(['Trésorerie en fin de mois (début + encaissements − décaissements)', ...self::cells($shown, 'cash.closing', $result->closingCash), null]);
        $table->add(['Besoin de financement (solde le plus bas, s’il est négatif)', $shown('cash.need', $result->financingNeed), ...array_fill(0, \count($months), null)]);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    public static function statements(string $name, StatementsResult $result, \Closure $shown): ExportTable
    {
        if ('income' === $name) {
            $table = new ExportTable('Compte de résultat prévisionnel', [new Column('Poste', width: 36), ...self::months($result->months), new Column('Total', ColumnKind::Amount, 14)]);
            foreach (ForecastStatements::INCOME as $line => $label) {
                $table->add([$label, ...$result->lines[$line], $shown('income.'.$line, $result->total($line))]);
            }
            $table->add(['Résultat avant impôt (ventes − charges)', ...$result->results, $shown('income.beforeTax', $result->beforeTax)]);
            $table->add(['Impôt sur les bénéfices ('.FrenchFormat::number($result->taxRate).' % du résultat positif)', ...array_fill(0, \count($result->months), null), $shown('income.tax', $result->tax)]);
            $table->add(['Résultat net prévisionnel', ...array_fill(0, \count($result->months), null), $shown('income.net', $result->net)]);

            return $table;
        }
        $table = new ExportTable('Bilan prévisionnel', [new Column('Côté', width: 8), new Column('Poste', width: 36), new Column('Montant', ColumnKind::Amount, 16)]);
        foreach (ForecastStatements::ASSETS as $line => $label) {
            $table->add(['Actif', $label, $shown('balance.'.$line, $result->assets[$line])]);
        }
        $table->add(['Actif', 'Total de l’actif', $shown('balance.total', $result->assetsTotal())]);
        foreach (ForecastStatements::LIABILITIES as $line => $label) {
            $table->add(['Passif', $label, $shown('balance.'.$line, $result->liabilities[$line])]);
        }
        $table->add(['Passif', 'Total du passif', $result->liabilitiesTotal()]);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    public static function sales(string $name, SalesVarianceResult $result, \Closure $shown): ExportTable
    {
        $margin = 'margin' === $name;
        $parts = $margin ? $result->margin : $result->turnover;
        $table = new ExportTable($margin ? 'Écarts sur marge' : 'Écarts sur chiffre d’affaires', [
            new Column('Produit', ColumnKind::Code),
            new Column('Quantité budgétée', width: 14),
            new Column($margin ? 'Marge unitaire budgétée' : 'Prix budgété', ColumnKind::Amount, 14),
            new Column($margin ? 'Marge budgétée' : 'CA budgété', ColumnKind::Amount, 14),
            new Column('Quantité réelle', width: 14),
            new Column($margin ? 'Marge réelle (coût préétabli)' : 'CA réel', ColumnKind::Amount, 14),
            new Column($margin ? 'Réel à la marge budgétée' : 'Réel au prix budgété', ColumnKind::Amount, 14),
        ]);
        foreach ($result->products as $product) {
            $table->add([
                $product->code,
                FrenchFormat::number($product->budgetQuantity),
                $margin ? $product->budgetUnitMargin() : $product->budgetPrice,
                $margin ? $product->budgetMargin() : $product->budgetRevenue(),
                FrenchFormat::number($product->actualQuantity),
                $margin ? $product->actualMargin() : $product->actualRevenue,
                $margin ? $product->actualAtBudgetMargin() : $product->actualAtBudgetPrice(),
            ]);
        }
        $table->add(['Total', FrenchFormat::number($result->budgetQuantity), $parts['average'], $parts['budget'], FrenchFormat::number($result->actualQuantity), $parts['actual'], null]);
        $key = $margin ? 'margin' : 'turnover';
        foreach (self::salesParts($margin) as $part => $label) {
            $table->add([$label, null, null, null, null, $shown('variance.'.$key.'.'.$part, $parts[$part]), self::sense($parts[$part], true)]);
        }

        return $table;
    }

    /** @return array<string, string> the variances of a sales table, with their calculation */
    public static function salesParts(bool $margin): array
    {
        return [
            'global' => 'Écart global (réel − budget)',
            'unit' => $margin ? 'Écart sur marge unitaire (marge réelle − quantité réelle × marge budgétée)' : 'Écart sur prix (CA réel − quantité réelle × prix budgété)',
            'volume' => 'Écart sur volume (réel au budgété − budget)',
            'quantity' => 'dont écart sur quantité ((Σ réelle − Σ budgétée) × moyenne budgétée)',
            'composition' => 'dont écart sur composition (volume − quantité)',
        ];
    }

    /** @param \Closure(string, Money): ?Money $shown */
    public static function costs(CostVarianceResult $result, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Écarts sur coûts', [
            new Column('Élément', width: 26),
            new Column('Quantité préétablie', width: 14),
            new Column('Coût préétabli', ColumnKind::Amount, 14),
            new Column('Quantité réelle', width: 14),
            new Column('Coût réel', ColumnKind::Amount, 14),
            new Column('Écart global', ColumnKind::Amount, 14),
            new Column('Sur quantité / rendement', ColumnKind::Amount, 14),
            new Column('Sur prix / budget', ColumnKind::Amount, 14),
            new Column('Sur activité', ColumnKind::Amount, 14),
        ]);
        foreach ($result->rows as $i => $row) {
            $table->add([
                $row->element->label,
                FrenchFormat::quantity(BudgetRounding::hundredths($row->standardQuantity)),
                $shown('variance.cost.'.$i.'.standard', $row->standardCost),
                FrenchFormat::quantity(BudgetRounding::hundredths($row->element->actualQuantity)),
                $row->element->actualCost,
                $shown('variance.cost.'.$i.'.global', $row->global),
                $shown('variance.cost.'.$i.'.quantity', $row->quantity),
                $shown('variance.cost.'.$i.'.price', $row->price),
                null === $row->activity ? null : $shown('variance.cost.'.$i.'.activity', $row->activity),
            ]);
        }
        $table->add(['Total', null, $result->standardTotal(), null, $result->actualTotal(), $result->globalTotal(), null, null, null]);

        return $table;
    }

    /**
     * @param array{lines: list<TrackingRow>, products: list<TrackingRow>} $tracking
     * @param list<\DateTimeImmutable>                                     $months
     */
    public static function actual(array $tracking, array $months): ExportTable
    {
        $columns = [];
        foreach ($months as $month) {
            $columns[] = new Column(FrenchFormat::period($month), ColumnKind::Amount, 14);
        }
        $table = new ExportTable('Réalisé contre budget', [new Column('Ligne', width: 40), new Column('', width: 10), ...$columns, new Column('Cumul lu', ColumnKind::Amount, 14)]);
        foreach ([...$tracking['lines'], ...$tracking['products']] as $row) {
            $table->add([$row->label, 'Budget', ...$row->budget, $row->budgetToDate()]);
            $table->add([$row->label, 'Réalisé', ...$row->actual, $row->actualToDate()]);
            $gaps = [];
            foreach ($row->budget as $m => $budget) {
                $gaps[] = $row->gap($m);
            }
            $table->add([$row->label, 'Écart', ...$gaps, $row->gapToDate()]);
        }

        return $table;
    }

    /** « Favorable » or « Défavorable » for a non-nil variance: a positive one favours sales, not costs. */
    public static function sense(Money $variance, bool $sales): ?string
    {
        if ($variance->isZero()) {
            return null;
        }

        return $variance->isPositive() === $sales ? 'Favorable' : 'Défavorable';
    }

    /**
     * @param list<\DateTimeImmutable> $months
     *
     * @return list<Column>
     */
    private static function months(array $months): array
    {
        return array_map(static fn (\DateTimeImmutable $month): Column => new Column(FrenchFormat::period($month), ColumnKind::Amount, 14), $months);
    }

    /**
     * @param \Closure(string, Money): ?Money $shown
     * @param list<Money>                     $values
     *
     * @return list<?Money>
     */
    private static function cells(\Closure $shown, string $prefix, array $values): array
    {
        $cells = [];
        foreach ($values as $m => $value) {
            $cells[] = $shown($prefix.'.'.$m, $value);
        }

        return $cells;
    }
}
