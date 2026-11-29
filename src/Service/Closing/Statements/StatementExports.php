<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Export\Column;
use App\Service\Shared\Export\ColumnKind;
use App\Service\Shared\Export\ExportTable;
use App\Service\Shared\Money;

/**
 * The financial statements for the spreadsheet (step 5.7): the balance sheet, the income statement
 * and the intermediate management balances, line for line as the screens draw them - each post that
 * holds something, its rubric's total, the results where they fall -, the previous exercise beside
 * when there is one. Amounts are numbers in the file.
 */
final class StatementExports
{
    public const array TABLES = ['balance-sheet', 'income', 'intermediate'];

    public static function table(string $table, StatementsReading $reading): ExportTable
    {
        return match ($table) {
            'balance-sheet' => self::balanceSheet($reading),
            'income' => self::income($reading),
            default => self::intermediate($reading),
        };
    }

    private static function balanceSheet(StatementsReading $reading): ExportTable
    {
        $report = $reading->report();
        $previous = $report->hasPrevious ? (string) $reading->previousExercise?->getCode() : null;
        $columns = [new Column('Côté', width: 8), new Column('Rubrique', width: 34), new Column('Poste', width: 50), new Column('Brut', ColumnKind::Amount), new Column('Amort. et dépréc.', ColumnKind::Amount), new Column('Net '.$reading->exercise()->getCode(), ColumnKind::Amount)];
        if (null !== $previous) {
            $columns[] = new Column('Net '.$previous, ColumnKind::Amount);
        }
        $table = new ExportTable('Bilan', $columns);
        foreach (['Actif' => [$report->assets, $report->assetsTotal()], 'Passif' => [$report->liabilities, $report->liabilitiesTotal()]] as $side => [$rubrics, $total]) {
            $assets = 'Actif' === $side;
            foreach ($rubrics as $rubric) {
                if ($rubric->isEmpty()) {
                    continue;
                }
                $label = (string) ($rubric->rubric->label ?? '');
                foreach ($rubric->visiblePosts() as $post) {
                    self::add($table, null !== $previous, [$side, $label, $post->post->label, $assets ? $post->gross : null, $assets ? $post->depreciation : null, $post->net()], $post->previous);
                }
                if (null !== $rubric->rubric->total) {
                    self::add($table, null !== $previous, [$side, $label, $rubric->rubric->total, $assets ? $rubric->gross : null, $assets ? $rubric->depreciation : null, $rubric->net()], $rubric->previous);
                }
            }
            self::add($table, null !== $previous, [$side, '', (string) $total->rubric->total, $assets ? $total->gross : null, $assets ? $total->depreciation : null, $total->net()], $total->previous);
        }

        return $table;
    }

    private static function income(StatementsReading $reading): ExportTable
    {
        $report = $reading->report();
        $previous = $report->hasPrevious ? (string) $reading->previousExercise?->getCode() : null;
        $columns = [new Column('Rubrique', width: 34), new Column('Ligne', width: 56), new Column($reading->exercise()->getCode(), ColumnKind::Amount)];
        if (null !== $previous) {
            $columns[] = new Column($previous, ColumnKind::Amount);
        }
        $table = new ExportTable('Compte de résultat', $columns);
        foreach ($report->income as $rubric) {
            $label = (string) ($rubric->rubric->label ?? '');
            if (!$rubric->isEmpty()) {
                foreach ($rubric->visiblePosts() as $post) {
                    self::add($table, null !== $previous, [$label, $post->post->label, $post->gross], $post->previous);
                    if ($post->post->code === $report->layout->turnover['after']) {
                        self::add($table, null !== $previous, [$label, $report->turnover->label, $report->turnover->amount], $report->turnover->previous);
                    }
                }
                if (null !== $rubric->rubric->total) {
                    self::add($table, null !== $previous, [$label, $rubric->rubric->total, $rubric->gross], $rubric->previous);
                }
            }
            foreach ($report->resultsAfter($rubric->rubric->code) as $result) {
                self::add($table, null !== $previous, ['Résultat', $result->label, $result->amount], $result->previous);
            }
        }

        return $table;
    }

    private static function intermediate(StatementsReading $reading): ExportTable
    {
        $report = $reading->report();
        $previous = $report->hasPrevious ? (string) $reading->previousExercise?->getCode() : null;
        $columns = [new Column('Solde', width: 44), new Column('Ligne', width: 56), new Column($reading->exercise()->getCode(), ColumnKind::Amount)];
        if (null !== $previous) {
            $columns[] = new Column($previous, ColumnKind::Amount);
        }
        $table = new ExportTable('Soldes intermédiaires de gestion', $columns);
        foreach ($report->intermediate as $item) {
            $balance = ($item->memo ? 'Pour mémoire : ' : '').$item->balance->label;
            foreach ($item->terms as $term) {
                self::add($table, null !== $previous, [$balance, $term->label, $term->amount], $term->previous);
            }
            self::add($table, null !== $previous, [$balance, '= '.$item->balance->label, $item->balance->amount], $item->balance->previous);
        }

        return $table;
    }

    /** @param list<string|Money|null> $cells */
    private static function add(ExportTable $table, bool $withPrevious, array $cells, ?Money $previous): void
    {
        if ($withPrevious) {
            $cells[] = $previous;
        }
        $table->add($cells);
    }
}
