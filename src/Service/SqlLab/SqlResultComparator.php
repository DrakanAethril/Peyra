<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/**
 * A mission's query corrected by its **result**, never by its text (step 5.6, conception § 7),
 * pure: the student's result (as their browser printed it) against the answer key's query's result
 * on the same base. Column names are not compared - an alias is the student's choice -, their
 * number and order are. A value that reads as a number is compared to the cent (rounded half up:
 * a sum the browser printed « 40833.00000000001 » is 40833.00), any other value as written, NULL
 * apart. The rows are compared as a bag, or in order when the answer key's query sorts them.
 */
final class SqlResultComparator
{
    private const string NUMBER = '/^-?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?$/';

    public static function compare(SqlResult $expected, SqlResult $submitted, bool $ordered): SqlComparison
    {
        $columns = [\count($expected->columns), \count($submitted->columns)];
        $counts = [\count($expected->rows), \count($submitted->rows)];
        if ($columns[0] !== $columns[1]) {
            return new SqlComparison(SqlVerdict::Columns, $columns[0], $columns[1], $counts[0], $counts[1]);
        }
        $want = array_map(self::key(...), $expected->rows);
        $have = array_map(self::key(...), $submitted->rows);
        if ($counts[0] !== $counts[1]) {
            [$missing, $extra] = self::bagDifference($want, $have);

            return new SqlComparison(SqlVerdict::RowCount, $columns[0], $columns[1], $counts[0], $counts[1], $missing, $extra);
        }
        [$missing, $extra] = self::bagDifference($want, $have);
        if ($missing > 0) {
            return new SqlComparison(SqlVerdict::Rows, $columns[0], $columns[1], $counts[0], $counts[1], $missing, $extra);
        }
        if ($ordered && $want !== $have) {
            return new SqlComparison(SqlVerdict::Order, $columns[0], $columns[1], $counts[0], $counts[1]);
        }

        return new SqlComparison(SqlVerdict::Same, $columns[0], $columns[1], $counts[0], $counts[1]);
    }

    /** A value as compared: null, a number to the cent, or the text. */
    public static function normalise(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }
        $trimmed = trim($value);
        if (1 === preg_match(self::NUMBER, $trimmed)) {
            try {
                return (string) BigDecimal::of($trimmed)->toScale(2, RoundingMode::HalfUp);
            } catch (MathException) {
                return $value;
            }
        }

        return $value;
    }

    /** @param list<?string> $row */
    private static function key(array $row): string
    {
        return json_encode(array_map(self::normalise(...), $row), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<string> $want
     * @param list<string> $have
     *
     * @return array{int, int} expected rows missing, rows in excess
     */
    private static function bagDifference(array $want, array $have): array
    {
        $left = [];
        foreach ($want as $key) {
            $left[$key] = ($left[$key] ?? 0) + 1;
        }
        $extra = 0;
        foreach ($have as $key) {
            if (($left[$key] ?? 0) > 0) {
                --$left[$key];
            } else {
                ++$extra;
            }
        }

        return [array_sum($left), $extra];
    }
}
