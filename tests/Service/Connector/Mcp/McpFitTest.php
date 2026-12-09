<?php

declare(strict_types=1);

namespace App\Tests\Service\Connector\Mcp;

use App\Service\Connector\Mcp\McpToolResult;
use App\Service\Connector\Mcp\Reading\McpFit;
use PHPUnit\Framework\TestCase;

/** A chunk's preview brought under 30 Ko by cutting its longest lists, the cut said with each list's full count. */
final class McpFitTest extends TestCase
{
    public function testAShortAnswerIsLeftAsItIs(): void
    {
        $data = ['accepted' => true, 'preview' => ['pieces' => [['n' => 1], ['n' => 2]], 'cash' => []]];

        self::assertSame($data, McpFit::cut($data, 'preview', ['pieces', 'cash']));
    }

    public function testTheLongestListsAreHalvedUntilTheAnswerFits(): void
    {
        $piece = ['path' => 'operations[0].documents[0]', 'kind' => 'purchase_invoice', 'third_party' => 'F0001 Minoterie', 'excluding_tax' => '1234.56'];
        $data = ['accepted' => true, 'preview' => ['pieces' => array_fill(0, 600, $piece), 'cash' => array_fill(0, 3, ['month' => '2026-01']), 'derived' => array_fill(0, 200, $piece)]];

        $fit = McpFit::cut($data, 'preview', ['pieces', 'cash', 'derived']);

        self::assertLessThan(McpToolResult::LIMIT, \strlen(json_encode($fit, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)));
        $preview = $fit['preview'];
        self::assertIsArray($preview);
        self::assertIsArray($preview['pieces']);
        self::assertCount(3, \is_array($preview['cash']) ? $preview['cash'] : [], 'Une liste courte n’est pas coupée.');
        self::assertSame(['pieces' => \sprintf('%d sur 600 : lis le reste avec `dossier_get`', \count($preview['pieces']))], array_intersect_key(\is_array($fit['truncated'] ?? null) ? $fit['truncated'] : [], ['pieces' => true]));
        self::assertSame($piece, $preview['pieces'][0]);
    }
}
