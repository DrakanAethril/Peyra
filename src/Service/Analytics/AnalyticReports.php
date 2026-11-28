<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\Entity\Analytics\AnalyticAxis;
use App\Entity\Analytics\AnalyticSection;
use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\Money;

/** The analytic states as spreadsheet tables (lot 5: every result exports), and the balance's total. */
final class AnalyticReports
{
    /** @param list<AnalyticBalanceSection> $sections */
    public static function total(array $sections): AnalyticBalanceLine
    {
        $totals = array_map(static fn (AnalyticBalanceSection $section): AnalyticBalanceLine => $section->total(), $sections);

        return new AnalyticBalanceLine(
            null,
            'Total de l’axe',
            Money::sum(array_map(static fn (AnalyticBalanceLine $line): Money => $line->charges, $totals)),
            Money::sum(array_map(static fn (AnalyticBalanceLine $line): Money => $line->products, $totals)),
        );
    }

    /** @param list<AnalyticBalanceSection> $sections */
    public static function balanceTable(AnalyticAxis $axis, array $sections): ExportTable
    {
        $table = new ExportTable('Balance analytique '.$axis->getCode(), [
            new Column('Section', ColumnKind::Code),
            new Column('Compte', ColumnKind::Code),
            new Column('Intitulé', width: 40),
            new Column('Charges', ColumnKind::AmountCell),
            new Column('Produits', ColumnKind::AmountCell),
            new Column('Résultat', ColumnKind::Amount),
        ]);
        foreach ($sections as $section) {
            foreach ($section->lines as $line) {
                $table->add([$section->section->getCode(), $line->account, $line->label, $line->charges, $line->products, $line->result()]);
            }
            $total = $section->total();
            $table->add([$section->section->getCode(), null, $total->label, $total->charges, $total->products, $total->result()]);
        }

        return $table;
    }

    /** @param list<AnalyticLedgerRow> $rows */
    public static function ledgerTable(AnalyticSection $section, array $rows): ExportTable
    {
        $table = new ExportTable('Grand livre analytique '.$section->getCode(), [
            new Column('Date', ColumnKind::Day),
            new Column('Pièce', width: 24),
            new Column('Compte', ColumnKind::Code),
            new Column('Libellé', width: 40),
            new Column('Taux', width: 10),
            new Column('Débit', ColumnKind::AmountCell),
            new Column('Crédit', ColumnKind::AmountCell),
            new Column('Solde', ColumnKind::Amount),
        ]);
        foreach ($rows as $row) {
            $table->add([$row->date, $row->reference, $row->account, $row->label, $row->rate, $row->debit, $row->credit, $row->balance]);
        }

        return $table;
    }

    /** @param array{charges: list<ReconciliationRow>, products: list<ReconciliationRow>, result: list<ReconciliationRow>, control: Money} $table */
    public static function reconciliationTable(AnalyticAxis $axis, array $table): ExportTable
    {
        $export = new ExportTable('Rapprochement '.$axis->getCode(), [
            new Column('Repère', ColumnKind::Code),
            new Column('Ligne', width: 40),
            new Column('Montant', ColumnKind::Amount),
            new Column('Calcul ou source', width: 50),
        ]);
        foreach ([...$table['charges'], ...$table['products'], ...$table['result']] as $row) {
            $export->add([$row->letter, $row->label, $row->amount, $row->source]);
        }
        $export->add(['', 'Contrôle : produits − charges de la comptabilité générale', $table['control'], 'H − A']);

        return $export;
    }
}
