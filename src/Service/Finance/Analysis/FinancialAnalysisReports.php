<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The tables of the financial analysis as spreadsheet tables (lot 5: every result exports), each line
 * with its calculation. `$shown` gives what a cell displays: the tool's figure, or - at « Aucun
 * filet » - what the student typed (null: nothing yet).
 */
final class FinancialAnalysisReports
{
    public const array TABLES = ['sig', 'retreated', 'caf', 'value-added', 'functional', 'indicators'];

    /** @param \Closure(string, Money): ?Money $shown */
    public static function table(string $name, FinancialAnalysisReading $reading, \Closure $shown): ExportTable
    {
        $management = $reading->management ?? throw new \LogicException('No analysis.');
        $functional = $reading->functional ?? throw new \LogicException('No analysis.');

        return match ($name) {
            'sig' => self::lines('Soldes intermédiaires de gestion', $management->sig, $shown),
            'retreated' => self::retreated($management, $shown),
            'caf' => self::caf($management, $shown),
            'value-added' => self::sharing($management, $shown),
            'functional' => self::functional($functional, $shown),
            default => self::indicators($functional, $shown),
        };
    }

    /**
     * @param list<AnalysisLine>             $lines
     * @param \Closure(string, Money): ?Money $shown
     */
    private static function lines(string $title, array $lines, \Closure $shown): ExportTable
    {
        $table = new ExportTable($title, [new Column('Ligne', width: 44), new Column('Montant', ColumnKind::Amount, 16), new Column('Calcul', width: 70)]);
        foreach ($lines as $line) {
            $table->add([$line->label, null === $line->cell ? $line->amount : $shown($line->cell, $line->amount), $line->formula]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function retreated(ManagementResult $management, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Soldes intermédiaires de gestion retraités', [new Column('Ligne', width: 44), new Column('PCG', ColumnKind::Amount, 16), new Column('Retraitement', ColumnKind::Amount, 16), new Column('Retraité', ColumnKind::Amount, 16), new Column('Calcul', width: 70)]);
        foreach ($management->retreated as $line) {
            $table->add([$line->label, $line->pcg, $line->change, null === $line->cell ? $line->retreated : $shown($line->cell, $line->retreated), $line->formula]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function caf(ManagementResult $management, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Capacité d’autofinancement', [new Column('Ligne', width: 60), new Column('Montant', ColumnKind::Amount, 16), new Column('Calcul', width: 50)]);
        $table->add(['Méthode soustractive (à partir de l’EBE)', null, null]);
        foreach ($management->subtractive as $line) {
            $table->add([$line->label, $line->amount, $line->formula]);
        }
        $table->add(['= Capacité d’autofinancement', $shown('caf.subtractive', $management->cafFromEbe), null]);
        $table->add(['Méthode additive (à partir du résultat)', null, null]);
        foreach ($management->additive as $line) {
            $table->add([$line->label, $line->amount, $line->formula]);
        }
        $table->add(['= Capacité d’autofinancement', $shown('caf.additive', $management->cafFromResult), null]);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function sharing(ManagementResult $management, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Répartition de la valeur ajoutée', [new Column('Bénéficiaire', width: 30), new Column('Montant', ColumnKind::Amount, 16), new Column('Part de la VA (%)', width: 16), new Column('Calcul', width: 70)]);
        foreach ($management->sharing as $share) {
            $percent = null === $share->percent ? null : $shown('va.'.$share->key.'.share', Money::cents($share->percent->getUnscaledValue()->toInt()));
            $table->add([$share->label, $shown('va.'.$share->key, $share->amount), null === $percent ? '' : FrenchFormat::quantity($percent->toDecimal()), $share->formula]);
        }
        $table->add(['Valeur ajoutée', $management->valueAdded, '100', 'solde intermédiaire de gestion']);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function functional(FunctionalResult $functional, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Bilan fonctionnel', [new Column('Masse', width: 34), new Column('Ligne', width: 56), new Column('Montant', ColumnKind::Amount, 16), new Column('Source', width: 60)]);
        foreach (FunctionalMass::cases() as $mass) {
            $amounts = $functional->mass($mass);
            foreach ($amounts->lines as $line) {
                $table->add([$mass->label(), $line->label, $line->amount, $line->formula]);
            }
            $table->add([$mass->label(), 'Total', $shown('functional.'.$mass->value, $amounts->total), null]);
        }
        $table->add(['Total des emplois', null, $functional->uses(), null]);
        $table->add(['Total des ressources', null, $functional->resources(), null]);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function indicators(FunctionalResult $functional, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Équilibre financier', [new Column('Indicateur', width: 50), new Column('Montant', ColumnKind::Amount, 16), new Column('Calcul', width: 60)]);
        foreach (self::indicatorRows($functional) as [$cell, $label, $amount, $formula]) {
            $table->add([$label, $shown($cell, $amount), $formula]);
        }

        return $table;
    }

    /** @return list<array{0: string, 1: string, 2: Money, 3: string}> cell, label, amount, calculation */
    public static function indicatorRows(FunctionalResult $functional): array
    {
        return [
            ['functional.RS', 'Ressources stables', $functional->stableResources(), 'ressources propres + dettes financières stables'],
            ['functional.FRNG', 'Fonds de roulement net global (FRNG)', $functional->workingCapital(), 'ressources stables − emplois stables'],
            ['functional.BFRE', 'Besoin en fonds de roulement d’exploitation (BFRE)', $functional->operatingRequirement(), 'actif circulant d’exploitation − passif circulant d’exploitation'],
            ['functional.BFRHE', 'Besoin en fonds de roulement hors exploitation (BFRHE)', $functional->otherRequirement(), 'actif circulant hors exploitation − passif circulant hors exploitation'],
            ['functional.BFR', 'Besoin en fonds de roulement (BFR)', $functional->requirement(), 'BFRE + BFRHE'],
            ['functional.TN', 'Trésorerie nette (TN)', $functional->netCash(), 'trésorerie active − trésorerie passive (= FRNG − BFR)'],
        ];
    }
}
