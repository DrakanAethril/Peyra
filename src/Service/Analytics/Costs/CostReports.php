<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The tables of a full-cost study as spreadsheet tables (lot 5: every result exports), each with
 * its calculation or its source. `$shown` gives what a cell displays: the tool's figure, or - a
 * table « à remplir » - what the student typed (null: nothing yet).
 */
final class CostReports
{
    public const array TABLES = ['distribution', 'costs', 'results', 'absorption'];

    /** @param \Closure(string, Money): ?Money $shown */
    public static function table(string $name, FullCostResult $result, \Closure $shown): ExportTable
    {
        return match ($name) {
            'distribution' => self::distribution($result, $shown),
            'costs' => self::costs($result, $shown),
            'results' => self::results($result),
            default => self::absorption($result),
        };
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function distribution(FullCostResult $result, \Closure $shown): ExportTable
    {
        $columns = [new Column('Ligne', width: 40), new Column('Calcul ou source', width: 40)];
        foreach ($result->centres as $centre) {
            $columns[] = new Column($centre->label, ColumnKind::Amount, 16);
        }
        $columns[] = new Column('Total', ColumnKind::Amount, 16);
        $table = new ExportTable('Répartition des charges indirectes', $columns);
        foreach ($result->distribution as $row) {
            $cells = [$row->label, $row->source];
            foreach ($result->centres as $centre) {
                $amount = $row->amounts[$centre->code] ?? null;
                $cell = $row->cells[$centre->code] ?? null;
                $cells[] = null === $amount ? null : (null === $cell ? $amount : $shown($cell, $amount));
            }
            $cells[] = $row->total;
            $table->add($cells);
        }
        $units = ['Unité d’œuvre', 'nature choisie pour le centre'];
        $numbers = ['Nombre d’unités d’œuvre', 'hypothèse de l’étude'];
        $costs = ['Coût de l’unité d’œuvre', 'total de la répartition secondaire ÷ nombre d’unités d’œuvre'];
        foreach ($result->centres as $centre) {
            $cost = $result->unitCosts[$centre->code] ?? null;
            $units[] = $centre->role->isPrincipal() ? $centre->unit : null;
            $numbers[] = null === $centre->quantity ? null : FrenchFormat::number($centre->quantity);
            $costs[] = null === $cost ? null : $shown('uo.'.$centre->code, $cost);
        }
        foreach ([$units, $numbers, $costs] as $cells) {
            $cells[] = null;
            $table->add($cells);
        }
        foreach ($result->equations as $equation) {
            $table->add(['Prestations réciproques', $equation, ...array_fill(0, \count($result->centres) + 1, null)]);
        }

        return $table;
    }

    /** @param \Closure(string, Money): ?Money $shown */
    private static function costs(FullCostResult $result, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Coûts des produits', [
            new Column('Produit', ColumnKind::Code),
            new Column('Tableau', width: 32),
            new Column('Ligne', width: 40),
            new Column('Quantité', width: 12),
            new Column('Coût unitaire', ColumnKind::Amount, 14),
            new Column('Montant', ColumnKind::Amount, 16),
            new Column('Calcul ou source', width: 60),
        ]);
        foreach ($result->products as $costs) {
            foreach ($costs->tables() as $title => $lines) {
                foreach ($lines as $line) {
                    $unit = null === $line->unit ? null : ($line->total && '' !== $line->id ? $shown($line->id.'.unit', $line->unit) : $line->unit);
                    $table->add([
                        $costs->product->code,
                        $title,
                        $line->label,
                        null === $line->quantity ? null : FrenchFormat::number($line->quantity),
                        $unit,
                        '' === $line->id ? $line->amount : $shown($line->id, $line->amount),
                        $line->formula,
                    ]);
                }
            }
        }

        return $table;
    }

    /**
     * The partial costs (step 5.2b): each product's lines, then the compte de résultat différentiel
     * and what the threshold gives. A ratio is written in « Valeur » to two decimals.
     *
     * @param \Closure(string, Money): ?Money $shown
     */
    public static function partial(PartialCostResult $result, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Coûts partiels et seuil de rentabilité', [
            new Column('Produit', ColumnKind::Code),
            new Column('Ligne', width: 40),
            new Column('Quantité', width: 12),
            new Column('Coût unitaire', ColumnKind::Amount, 14),
            new Column('Montant', ColumnKind::Amount, 16),
            new Column('Valeur', width: 14),
            new Column('Calcul ou source', width: 60),
        ]);
        $ratio = static function (string $cell, ?BigDecimal $value, string $unit) use ($shown): ?string {
            $typed = null === $value ? null : $shown($cell, Money::cents($value->toScale(2)->getUnscaledValue()->toInt()));

            return null === $typed ? null : FrenchFormat::amount($typed).$unit;
        };
        foreach ($result->products as $costs) {
            $code = $costs->product->code;
            foreach ($costs->lines as $line) {
                $unit = null === $line->unit ? null : ($line->total && '' !== $line->id ? $shown($line->id.'.unit', $line->unit) : $line->unit);
                $table->add([$code, $line->label, null === $line->quantity ? null : FrenchFormat::number($line->quantity), $unit, '' === $line->id ? $line->amount : $shown($line->id, $line->amount), null, $line->formula]);
            }
            $table->add([$code, 'Taux de marge sur coût variable', null, null, null, $ratio('partial.'.$code.'.rate', $costs->rate, ' %'), 'marge sur coût variable ÷ chiffre d’affaires']);
            $table->add([$code, 'Quantité au seuil de rentabilité', null, null, null, $ratio('partial.'.$code.'.threshold_quantity', $costs->thresholdQuantity, ''), 'quantité vendue × charges fixes ÷ marge sur coût variable (composition des ventes constante)']);
        }
        $rows = [
            ['Chiffre d’affaires', $result->sales, 'somme des produits'],
            ['Coût variable', $result->variable, 'somme des produits'],
            ['Marge sur coût variable', $shown('partial.margin', $result->margin), 'chiffre d’affaires − coût variable'],
        ];
        foreach ($rows as [$label, $amount, $formula]) {
            $table->add(['', $label, null, null, $amount, null, $formula]);
        }
        $table->add(['', 'Taux de marge sur coût variable', null, null, null, $ratio('partial.rate', $result->rate, ' %'), 'marge sur coût variable ÷ chiffre d’affaires']);
        foreach ($result->fixed as $line) {
            $table->add(['', $line->label, null, null, $shown($line->id, $line->amount), null, $line->formula]);
        }
        $table->add(['', 'Charges fixes de la période', null, null, $shown('partial.fixed', $result->fixedTotal), null, 'somme des charges fixes']);
        $table->add(['', 'dont charges fixes spécifiques', null, null, $result->specific, null, 'hypothèses de l’étude, par produit']);
        $table->add(['', 'dont charges fixes communes', null, null, $shown('partial.common', $result->common), null, 'charges fixes − charges fixes spécifiques']);
        $table->add(['', 'Résultat', null, null, $shown('partial.result', $result->result), null, 'marge sur coût variable − charges fixes']);
        $table->add(['', 'Seuil de rentabilité', null, null, null === $result->threshold ? null : $shown('partial.threshold', $result->threshold), null, 'charges fixes × chiffre d’affaires ÷ marge sur coût variable']);
        $table->add(['', 'Point mort (jours de la période)', null, null, null, $ratio('partial.threshold_days', $result->thresholdDays, ''), \sprintf('%d jours × charges fixes ÷ marge sur coût variable', $result->periodDays)]);
        $table->add(['', 'Marge de sécurité', null, null, null === $result->safety ? null : $shown('partial.safety', $result->safety), null, 'chiffre d’affaires − seuil de rentabilité']);
        $table->add(['', 'Indice de sécurité', null, null, null, $ratio('partial.safety_index', $result->safetyIndex, ' %'), 'marge de sécurité ÷ chiffre d’affaires']);
        $table->add(['', 'Levier opérationnel', null, null, null, $ratio('partial.leverage', $result->leverage, ''), 'marge sur coût variable ÷ résultat']);

        return $table;
    }

    /**
     * The rational imputation of the centres' fixed charges (step 5.2b).
     *
     * @param \Closure(string, Money): ?Money $shown
     */
    public static function rational(PartialCostResult $result, \Closure $shown): ExportTable
    {
        $table = new ExportTable('Imputation rationnelle des charges fixes', [
            new Column('Centre', width: 32),
            new Column('Total du centre', ColumnKind::Amount, 16),
            new Column('Part variable', width: 12),
            new Column('Charges variables', ColumnKind::Amount, 16),
            new Column('Charges fixes', ColumnKind::Amount, 16),
            new Column('Activité réelle', width: 14),
            new Column('Activité normale', width: 14),
            new Column('Coefficient', width: 12),
            new Column('Charges fixes imputées', ColumnKind::Amount, 16),
            new Column('Différence d’imputation', ColumnKind::Amount, 16),
            new Column('Charges imputées', ColumnKind::Amount, 16),
            new Column('Coût de l’unité d’œuvre', ColumnKind::Amount, 14),
        ]);
        foreach ($result->rational as $row) {
            $code = $row->split->centre->code;
            $table->add([
                $row->split->centre->label,
                $row->split->total,
                FrenchFormat::percent($row->split->variableRate),
                $shown('rational.'.$code.'.variable', $row->split->variable),
                $shown('rational.'.$code.'.fixed', $row->split->fixed),
                FrenchFormat::number($row->actual),
                FrenchFormat::number($row->normal),
                FrenchFormat::number($row->coefficient),
                $shown('rational.'.$code.'.imputed_fixed', $row->imputedFixed),
                $shown('rational.'.$code.'.difference', $row->difference),
                $row->imputed,
                null === $row->unitCost ? null : $shown('rational.'.$code.'.uo', $row->unitCost),
            ]);
        }

        return $table;
    }

    private static function results(FullCostResult $result): ExportTable
    {
        $table = new ExportTable('Résultats analytiques', [
            new Column('Produit', ColumnKind::Code),
            new Column('Désignation', width: 40),
            new Column('Chiffre d’affaires', ColumnKind::Amount, 16),
            new Column('Coût de revient', ColumnKind::Amount, 16),
            new Column('Résultat analytique', ColumnKind::Amount, 16),
        ]);
        foreach ($result->products as $costs) {
            $table->add([$costs->product->code, $costs->product->label, $costs->salesLine()->amount, $costs->costPriceLine()->amount, $costs->resultLine()->amount]);
        }
        $table->add(['', 'Total des produits étudiés', $result->totalSales(), $result->totalCostPrice(), $result->totalResult()]);

        return $table;
    }

    private static function absorption(FullCostResult $result): ExportTable
    {
        $table = new ExportTable('Imputation des centres', [
            new Column('Centre', width: 32),
            new Column('Total du centre', ColumnKind::Amount, 16),
            new Column('Unités d’œuvre consommées', width: 16),
            new Column('Imputé aux produits étudiés', ColumnKind::Amount, 16),
            new Column('Reste dans le centre', ColumnKind::Amount, 16),
        ]);
        foreach ($result->absorption as $row) {
            $table->add([$row->centre->label, $row->total, FrenchFormat::number($row->units), $row->imputed, $row->left]);
        }

        return $table;
    }
}
