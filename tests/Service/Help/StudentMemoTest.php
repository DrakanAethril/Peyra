<?php

declare(strict_types=1);

namespace App\Tests\Service\Help;

use App\Enum\Accounting\EntryState;
use App\Service\Help\StudentMemo;
use PHPUnit\Framework\TestCase;

final class StudentMemoTest extends TestCase
{
    private const string REGISTRY = __DIR__.'/../../../assets/shortcuts/registry.js';

    public function testEveryShortcutOfTheRegistryIsRead(): void
    {
        $source = (string) file_get_contents(self::REGISTRY);
        preg_match('/GLOBAL_SHORTCUTS\s*=\s*\[(.*?)\n\];/s', $source, $block);
        // Counted on the file itself, apart from the reader: one `combo:` per shortcut.
        $expected = substr_count($block[1], 'combo:');

        $rows = (new StudentMemo(self::REGISTRY))->shortcuts();

        self::assertGreaterThanOrEqual(9, $expected);
        self::assertCount($expected, $rows);
        self::assertSame('Ctrl+K', $rows[0]['combo']);
        self::assertSame('Ctrl K', $rows[0]['key']);
        self::assertSame('Recherche globale', $rows[0]['label']);
    }

    public function testTheEntryStatesAreTheEnumsOwn(): void
    {
        self::assertSame(['Brouillard', 'Validée'], array_map(static fn (EntryState $s): string => $s->label(), (new StudentMemo(self::REGISTRY))->entryStates()));
    }

    public function testAnUnreadableRegistryIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        (new StudentMemo('/nonexistent/registry.js'))->shortcuts();
    }
}
