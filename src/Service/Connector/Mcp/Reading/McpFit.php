<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Service\Connector\Mcp\McpToolResult;

/**
 * An answer brought under the connector's 30 Ko (conception § 17.7.4) by cutting its longest lists - a chunk's preview
 * may list hundreds of pieces -, the cut said in `truncated` with each list's full count, so that the model reads the
 * rest through `dossier_get`. A short answer is left as it is.
 */
final class McpFit
{
    /** What the answer keeps free under the limit, for the envelope and the keys the tool adds around it. */
    private const int MARGIN = 2 * 1024;

    /**
     * @param array<string, mixed> $data   the answer
     * @param list<string>         $within the keys of the lists that may be cut, inside $data[$key]
     * @param string               $rest   where the rest is read
     *
     * @return array<string, mixed>
     */
    public static function cut(array $data, string $key, array $within, string $rest = 'lis le reste avec `dossier_get`'): array
    {
        $part = $data[$key] ?? null;
        if (!\is_array($part)) {
            return $data;
        }
        $totals = [];
        while (self::size($data) > McpToolResult::LIMIT - self::MARGIN) {
            $longest = null;
            foreach ($within as $list) {
                if (\is_array($part[$list] ?? null) && \count($part[$list]) > 1 && (null === $longest || \count($part[$list]) > \count($part[$longest]))) {
                    $longest = $list;
                }
            }
            if (null === $longest) {
                break;
            }
            /** @var list<mixed> $rows */
            $rows = $part[$longest];
            $totals[$longest] ??= \count($rows);
            $part[$longest] = \array_slice($rows, 0, intdiv(\count($rows), 2));
            $data[$key] = $part;
        }
        $truncated = [];
        foreach ($totals as $list => $total) {
            $kept = \is_array($part[$list] ?? null) ? \count($part[$list]) : 0;
            $truncated[$list] = \sprintf('%d sur %d : %s', $kept, $total, $rest);
        }
        if ([] !== $truncated) {
            $data['truncated'] = $truncated;
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private static function size(array $data): int
    {
        return \strlen(json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
    }
}
