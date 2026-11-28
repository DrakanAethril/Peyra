<?php

declare(strict_types=1);

namespace App\Service\Finance\Investment;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The tables of an investment study as spreadsheet tables (lot 5: every result exports), each with
 * its calculation. `$shown` gives what a cell displays: the tool's figure, or - a table « à remplir »
 * - what the student typed (null: nothing yet).
 */
final class InvestmentReports
{
    public const array TABLES = ['flows', 'loan', 'comparison', 'plan'];

    /** @param \Closure(string, Money): ?Money $shown */
    public static function table(string $name, InvestmentCalculation $calculation, \Closure $shown): ?ExportTable
    {
        return match ($name) {
            'flows' => null === $calculation->project ? null : self::flows($calculation->project, $shown),
            'loan' => null === $calculation->loan ? null : self::loan($calculation->loan, $shown),
            'comparison' => null === $calculation->comparison ? null : self::comparison($calculation->comparison, $shown),
            'plan' => null === $calculation->plan ? null : self::plan($calculation->plan, $shown),
            default => null,
        };
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function flows(InvestmentProject $project, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Flux nets de trésorerie', [new Column('Ligne', width: 44), ...array_map(static fn (ProjectYear $year): Column => new Column('Année '.$year->year, ColumnKind::Amount, 14), $project->years)]);
        $line = static function (string $label, \Closure $of) use ($project): array {
            return [$label, ...array_map($of, $project->years)];
        };
        $table->add($line('Chiffre d’affaires', static fn (ProjectYear $y): Money => $y->revenue));
        $table->add($line('− Charges décaissables', static fn (ProjectYear $y): Money => $y->charges));
        $table->add($line('= Excédent brut d’exploitation', static fn (ProjectYear $y): Money => $y->ebe()));
        $table->add($line('− Dotations aux amortissements (linéaire)', static fn (ProjectYear $y): Money => $y->depreciation));
        $table->add($line('= Résultat avant impôt', static fn (ProjectYear $y): Money => $y->beforeTax()));
        $table->add($line('− IS ('.FrenchFormat::number($project->input->taxRate).' %)', static fn (ProjectYear $y): Money => $y->tax));
        $table->add($line('= CAF (résultat net + dotations)', static fn (ProjectYear $y): Money => $y->caf()));
        $table->add($line('Investissement', static fn (ProjectYear $y): Money => $y->investment));
        $table->add($line('Besoin en fonds de roulement (et sa récupération)', static fn (ProjectYear $y): Money => $y->workingCapital));
        $table->add($line('Valeur résiduelle nette d’IS', static fn (ProjectYear $y): Money => $y->residual));
        $table->add($line('= Flux net de trésorerie', static fn (ProjectYear $y): ?Money => $shown('flow.'.$y->year, $y->flow)));
        $table->add($line('Coefficient (1 + '.FrenchFormat::number($project->input->discountRate).' %)⁻ᵏ', static fn (ProjectYear $y): string => FrenchFormat::number(InvestmentRounding::coefficient($y->coefficient))));
        $table->add($line('Flux actualisé', static fn (ProjectYear $y): ?Money => 0 === $y->year ? $y->discounted : $shown('disc.'.$y->year, $y->discounted)));
        $table->add($line('Cumul des flux actualisés', static fn (ProjectYear $y): Money => $y->cumulative));
        $none = array_fill(0, \count($project->years) - 1, null);
        $table->add(['Valeur actuelle nette (somme des flux actualisés)', $shown('npv', $project->npv), ...$none]);
        $irr = $shown('irr', Money::cents(null === $project->irrPercent() ? 0 : $project->irrPercent()->getUnscaledValue()->toInt()));
        $table->add(['Taux de rentabilité interne (%)', null === $project->irr || null === $irr ? null : FrenchFormat::number($irr->toDecimal()), ...$none]);
        $index = null === $project->index ? null : $shown('index', Money::cents($project->index->getUnscaledValue()->toInt()));
        $table->add(['Indice de profitabilité (1 + VAN ÷ capital investi)', null === $index ? null : FrenchFormat::number($index->toDecimal()), ...$none]);
        $table->add(['Délai de récupération actualisé', null === $project->payback ? 'non atteint' : self::payback($project->payback), ...$none]);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function loan(LoanSchedule $loan, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Tableau d’amortissement de l’emprunt', [
            new Column('Année', width: 8),
            new Column('Capital dû en début', ColumnKind::Amount, 16),
            new Column('Intérêts', ColumnKind::Amount, 14),
            new Column('Amortissement', ColumnKind::Amount, 14),
            new Column('Annuité', ColumnKind::Amount, 14),
            new Column('Capital dû en fin', ColumnKind::Amount, 16),
        ]);
        foreach ($loan->rows as $row) {
            $at = 'loan.'.$row->period.'.';
            $table->add([(string) $row->period, $row->opening, $shown($at.'interest', $row->interest), $shown($at.'amortization', $row->amortization), $shown($at.'payment', $row->payment), $row->closing]);
        }
        $table->add(['Total', null, $loan->totalInterest(), $loan->totalAmortization(), $loan->totalPayments(), null]);

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function comparison(FinancingComparison $comparison, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Comparaison des financements', [
            new Column('Mode', width: 18),
            new Column('Date', width: 8),
            new Column('Décaissement', ColumnKind::Amount, 14),
            new Column('Charge déductible', ColumnKind::Amount, 16),
            new Column('Économie d’IS', ColumnKind::Amount, 14),
            new Column('Décaissement net', ColumnKind::Amount, 16),
            new Column('Actualisé', ColumnKind::Amount, 14),
        ]);
        foreach ($comparison->modes as $mode) {
            foreach ($mode->dates as $date) {
                $table->add([$mode->label, (string) $date->date, $date->outflow, $date->deductible, $date->saving, $date->net(), $date->discounted]);
            }
            $table->add([$mode->label, 'Coût', null, null, null, null, $shown('cost.'.$mode->key, $mode->cost())]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function plan(FundingPlan $plan, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Plan de financement', [new Column('Ligne', width: 40), ...array_map(static fn (FundingPlanYear $year): Column => new Column('Année '.$year->year, ColumnKind::Amount, 14), $plan->years)]);
        $line = static function (string $label, \Closure $of) use ($plan): array {
            return [$label, ...array_map($of, $plan->years)];
        };
        $table->add($line('CAF (après intérêts et IS)', static fn (FundingPlanYear $y): Money => $y->caf));
        $table->add($line('Apport des associés', static fn (FundingPlanYear $y): Money => $y->contribution));
        $table->add($line('Emprunt', static fn (FundingPlanYear $y): Money => $y->borrowed));
        $table->add($line('Cession (valeur résiduelle nette d’IS)', static fn (FundingPlanYear $y): Money => $y->residual));
        $table->add($line('Récupération du BFR', static fn (FundingPlanYear $y): Money => $y->recovered));
        $table->add($line('= Total des ressources', static fn (FundingPlanYear $y): Money => $y->resources()));
        $table->add($line('Investissement', static fn (FundingPlanYear $y): Money => $y->investment));
        $table->add($line('Besoin en fonds de roulement', static fn (FundingPlanYear $y): Money => $y->workingCapital));
        $table->add($line('Remboursement de l’emprunt', static fn (FundingPlanYear $y): Money => $y->repayment));
        $table->add($line('= Total des emplois', static fn (FundingPlanYear $y): Money => $y->uses()));
        $table->add($line('Écart (ressources − emplois)', static fn (FundingPlanYear $y): ?Money => $shown('plan.'.$y->year.'.gap', $y->gap())));
        $table->add($line('Trésorerie en fin d’année', static fn (FundingPlanYear $y): ?Money => $shown('plan.'.$y->year.'.cash', $y->closingCash)));

        return $table;
    }

    /** @param array{years: int, months: int, days: int} $payback */
    public static function payback(array $payback): string
    {
        return \sprintf('%d an%s, %d mois et %d jour%s', $payback['years'], $payback['years'] > 1 ? 's' : '', $payback['months'], $payback['days'], $payback['days'] > 1 ? 's' : '');
    }
}
