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
    public const array TABLES = ['sig', 'retreated', 'caf', 'value-added', 'functional', 'indicators', 'ratios', 'funding', 'flows', 'comparison'];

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
            'ratios' => self::ratios($reading, $shown),
            'funding' => self::funding($reading->funding ?? throw new \LogicException('No funding table.'), $reading->before ?? '', $shown),
            'flows' => self::flows($reading->funding ?? throw new \LogicException('No funding table.'), $shown),
            'comparison' => self::comparison($reading->comparison ?? throw new \LogicException('No comparison.')),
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

    /** @param \Closure(string, Money): ?Money $shown */
    private static function ratios(FinancialAnalysisReading $reading, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Ratios', [new Column('Famille', width: 14), new Column('Ratio', width: 40), new Column('N', width: 12), new Column('N-1 (sans retraitement)', width: 14), new Column('Unité', width: 8), new Column('Calcul', width: 80)]);
        $before = [];
        foreach ($reading->previousRatios ?? [] as $ratio) {
            $before[$ratio->key] = $ratio->value;
        }
        foreach ($reading->ratios as $ratio) {
            $hundredths = $ratio->hundredths();
            $value = null === $hundredths ? null : $shown($ratio->cell(), $hundredths);
            $previous = $before[$ratio->key] ?? null;
            $table->add([FinancialRatios::FAMILIES[$ratio->family], $ratio->label, null === $value ? '' : FrenchFormat::quantity($value->toDecimal()), null === $previous ? '' : FrenchFormat::quantity($previous), $ratio->unit, $ratio->formula]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function funding(FundingResult $funding, string $before, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Tableau de financement', [new Column('Partie', width: 24), new Column('Ligne', width: 56), new Column('Montant', ColumnKind::Amount, 16), new Column('Calcul', width: 80)]);
        foreach ($funding->uses as $line) {
            $table->add(['I. Emplois', $line->label, $line->amount, $line->formula]);
        }
        $table->add(['I. Emplois', 'Total des emplois', $shown('funding.E', $funding->usesTotal), null]);
        foreach ($funding->resources as $line) {
            $table->add(['I. Ressources', $line->label, null === $line->cell ? $line->amount : $shown($line->cell, $line->amount), $line->formula]);
        }
        $table->add(['I. Ressources', 'Total des ressources', $shown('funding.R', $funding->resourcesTotal), null]);
        $table->add(['I.', 'Variation du fonds de roulement net global', $shown('funding.dFRNG', $funding->workingCapitalChange()), 'ressources − emplois ; FRNG '.FrenchFormat::amount($funding->workingCapitalNow).' − FRNG '.FrenchFormat::amount($funding->workingCapitalBefore).' ('.$before.')']);
        foreach ($funding->allocation as $line) {
            $table->add(['II. Utilisation', $line->label, $shown((string) $line->cell, $line->amount), $line->formula]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function flows(FundingResult $funding, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Tableau des flux de trésorerie', [new Column('Flux', width: 30), new Column('Ligne', width: 50), new Column('Montant', ColumnKind::Amount, 16), new Column('Calcul', width: 60)]);
        foreach (self::flowSections($funding) as [$cell, $title, $lines, $total]) {
            foreach ($lines as $line) {
                $table->add([$title, $line->label, $line->amount, $line->formula]);
            }
            $table->add([$title, 'Total', $shown($cell, $total), null]);
        }
        $table->add(['Variation de trésorerie', null, $shown('flows.dTN', $funding->cashChange()), 'trésorerie nette '.FrenchFormat::amount($funding->netCashNow).' − '.FrenchFormat::amount($funding->netCashBefore)]);

        return $table;
    }

    /** @return list<array{0: string, 1: string, 2: list<AnalysisLine>, 3: Money}> cell, title, lines, total */
    public static function flowSections(FundingResult $funding): array
    {
        return [
            ['flows.activity', 'Flux de trésorerie liés à l’activité', $funding->activity, $funding->activityFlow()],
            ['flows.investment', 'Flux liés aux opérations d’investissement', $funding->investment, $funding->investmentFlow()],
            ['flows.financing', 'Flux liés aux opérations de financement', $funding->financing, $funding->financingFlow()],
        ];
    }

    /** @param array<string, list<ComparisonLine>> $comparison */
    private static function comparison(array $comparison): ExportTable
    {
        $table = new ExportTable('Comparaison N / N-1', [new Column('Tableau', width: 34), new Column('Ligne', width: 50), new Column('N', ColumnKind::Amount, 16), new Column('N-1', ColumnKind::Amount, 16), new Column('Variation', ColumnKind::Amount, 16), new Column('Variation (%)', width: 14)]);
        foreach ($comparison as $title => $lines) {
            foreach ($lines as $line) {
                $rate = $line->rate();
                $table->add([$title, $line->label, $line->now, $line->before, $line->change(), null === $rate ? '' : FrenchFormat::quantity($rate)]);
            }
        }

        return $table;
    }
}
