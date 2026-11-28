<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/**
 * What the comparison of a student's result with the answer key's says (SqlResultComparator): the
 * same result, or the first way it differs - the number of columns, of rows, the rows themselves
 * (how many expected rows are missing, how many are extra), their order when the order counts.
 */
enum SqlVerdict: string
{
    case Same = 'same';
    case Columns = 'columns';
    case RowCount = 'row_count';
    case Rows = 'rows';
    case Order = 'order';

    public function isRight(): bool
    {
        return self::Same === $this;
    }
}
