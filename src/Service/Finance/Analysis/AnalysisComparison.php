<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Shared\Money;

/**
 * The comparison of two exercises as a pure function (step 5.4b): each table of the analysis - the
 * management balances, the CAF, the sharing of the value added, the functional balance sheet and its
 * indicators - with N, N-1, the change and its rate. Both exercises are read on the books, without
 * retreatment (those typed are the exercise's own).
 */
final class AnalysisComparison
{
    /** @return array<string, list<ComparisonLine>> by table title */
    public static function compute(ManagementResult $now, ManagementResult $before, FunctionalResult $functionalNow, FunctionalResult $functionalBefore): array
    {
        $sig = [];
        foreach ($now->sig as $i => $line) {
            $sig[] = new ComparisonLine($line->label, $line->amount, $before->sig[$i]->amount ?? Money::zero());
        }
        $sharing = [];
        foreach ($now->sharing as $i => $share) {
            $sharing[] = new ComparisonLine($share->label, $share->amount, $before->sharing[$i]->amount ?? Money::zero());
        }
        $sharing[] = new ComparisonLine('Valeur ajoutée', $now->valueAdded, $before->valueAdded);
        $functional = [];
        foreach (FunctionalMass::cases() as $mass) {
            $functional[] = new ComparisonLine($mass->label(), $functionalNow->total($mass), $functionalBefore->total($mass));
        }
        $indicators = [];
        $rowsBefore = FinancialAnalysisReports::indicatorRows($functionalBefore);
        foreach (FinancialAnalysisReports::indicatorRows($functionalNow) as $i => [, $label, $amount]) {
            $indicators[] = new ComparisonLine($label, $amount, $rowsBefore[$i][2]);
        }

        return [
            'Soldes intermédiaires de gestion' => $sig,
            'Capacité d’autofinancement' => [new ComparisonLine('Capacité d’autofinancement', $now->cafFromResult, $before->cafFromResult)],
            'Répartition de la valeur ajoutée' => $sharing,
            'Bilan fonctionnel' => $functional,
            'Équilibre financier' => $indicators,
        ];
    }
}
