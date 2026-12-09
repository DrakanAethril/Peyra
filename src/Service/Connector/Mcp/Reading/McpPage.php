<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

/** A list cut in pages so that no answer passes 30 Ko. */
final class McpPage
{
    public const int SIZE = 40;

    /**
     * @template T
     *
     * @param list<T> $rows
     *
     * @return array{page: int, pages: int, total: int, rows: list<T>}
     */
    public static function of(array $rows, int $page, int $size = self::SIZE): array
    {
        $total = \count($rows);

        return [
            'page' => $page,
            'pages' => max(1, (int) ceil($total / $size)),
            'total' => $total,
            'rows' => \array_slice($rows, ($page - 1) * $size, $size),
        ];
    }
}
