<?php

declare(strict_types=1);

namespace App\Service\SqlLab;

/** A query SQLite refused, or a result too large to keep: the message is a French sentence. */
final class SqlQueryFailed extends \RuntimeException
{
}
