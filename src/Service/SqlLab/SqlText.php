<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * What is read in a query's text without running it (step 5.6), pure: whether it sorts its result
 * - an ORDER BY outside any parenthesis, strings and comments left out -, which makes the order of
 * the rows part of the answer when it is the answer key's query.
 */
final class SqlText
{
    public static function ordersRows(string $sql): bool
    {
        // Strings, quoted names and comments first: an « order by » inside one sorts nothing.
        $bare = preg_replace(["/'(?:[^']|'')*'/", '/"(?:[^"]|"")*"/', '/`[^`]*`/', '/--[^\n]*/', '#/\*.*?\*/#s'], ' ', $sql) ?? '';
        $depth = 0;
        $top = '';
        foreach (str_split($bare) as $char) {
            if ('(' === $char) {
                ++$depth;
            } elseif (')' === $char) {
                $depth = max(0, $depth - 1);
            } elseif (0 === $depth) {
                $top .= $char;
            }
        }

        return 1 === preg_match('/\border\s+by\b/i', $top);
    }
}
