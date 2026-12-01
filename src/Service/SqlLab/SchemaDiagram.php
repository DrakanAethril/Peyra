<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * The relational diagram of the teaching schema (Schéma des données, step 5.6), laid out by the
 * server, pure: a box per table at its place in TeachingSchema's grid (column, rank), a row per
 * column, and a curve from each column that refers to a table to that table's key. The template
 * draws it as SVG. Given some tables only (the Requêteur's « Tables affichées »), it closes the
 * gaps: a column left empty is dropped, the tables of a column move up; a key towards a table left
 * out draws no curve.
 *
 * @phpstan-type Box array{table: SchemaTable, x: int, y: int, width: int, height: int}
 * @phpstan-type Link array{from: string, to: string, path: string}
 */
final class SchemaDiagram
{
    public const int WIDTH = 220;
    public const int GAP_X = 70;
    public const int GAP_Y = 28;
    public const int HEAD = 24;
    public const int ROW = 17;
    public const int MARGIN = 20;

    /**
     * @param list<SchemaTable> $tables
     *
     * @return array{width: int, height: int, boxes: list<Box>, links: list<Link>}
     */
    public static function layout(array $tables): array
    {
        $byColumn = [];
        foreach ($tables as $table) {
            $byColumn[$table->gridColumn][$table->gridRank] = $table;
        }
        if ([] === $byColumn) {
            return ['width' => 0, 'height' => 0, 'boxes' => [], 'links' => []];
        }
        ksort($byColumn);
        $byColumn = array_values($byColumn);
        $boxes = [];
        $height = 0;
        foreach ($byColumn as $column => $ranked) {
            ksort($ranked);
            $y = self::MARGIN;
            foreach ($ranked as $table) {
                $boxHeight = self::HEAD + \count($table->columns) * self::ROW + 6;
                $boxes[$table->name] = ['table' => $table, 'x' => self::MARGIN + $column * (self::WIDTH + self::GAP_X), 'y' => $y, 'width' => self::WIDTH, 'height' => $boxHeight];
                $y += $boxHeight + self::GAP_Y;
            }
            $height = max($height, $y - self::GAP_Y + self::MARGIN);
        }
        $columns = \count($byColumn);
        $width = self::MARGIN * 2 + $columns * self::WIDTH + ($columns - 1) * self::GAP_X;

        $links = [];
        foreach ($boxes as $box) {
            foreach ($box['table']->columns as $i => $column) {
                $target = $column->referencedTable();
                if (null === $target || !isset($boxes[$target])) {
                    continue;
                }
                $to = $boxes[$target];
                $fromY = self::rowY($box, $i);
                $toY = self::rowY($to, self::keyRow($to['table']));
                if ($to['x'] > $box['x']) {
                    [$x1, $x2, $bend1, $bend2] = [$box['x'] + $box['width'], $to['x'], 40, -40];
                } elseif ($to['x'] < $box['x']) {
                    [$x1, $x2, $bend1, $bend2] = [$box['x'], $to['x'] + $to['width'], -40, 40];
                } else {
                    [$x1, $x2, $bend1, $bend2] = [$box['x'], $to['x'], -36, -36];
                }
                $links[] = [
                    'from' => $box['table']->name.'.'.$column->name,
                    'to' => $target,
                    'path' => \sprintf('M %d %d C %d %d, %d %d, %d %d', $x1, $fromY, $x1 + $bend1, $fromY, $x2 + $bend2, $toY, $x2, $toY),
                ];
            }
        }

        return ['width' => $width, 'height' => $height, 'boxes' => array_values($boxes), 'links' => $links];
    }

    /** @param Box $box */
    private static function rowY(array $box, int $row): int
    {
        return $box['y'] + self::HEAD + $row * self::ROW + intdiv(self::ROW, 2) + 3;
    }

    private static function keyRow(SchemaTable $table): int
    {
        foreach ($table->columns as $i => $column) {
            if ($column->primary) {
                return $i;
            }
        }

        return 0;
    }
}
