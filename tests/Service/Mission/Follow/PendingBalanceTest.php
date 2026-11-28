<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Follow;

use App\Service\Accounting\Entry\GridGroup;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Mission\Follow\PendingBalance;
use PHPUnit\Framework\TestCase;

/** « Écriture déséquilibrée laissée » (step 2.10): debits and credits of each pending entry apart. */
final class PendingBalanceTest extends TestCase
{
    public function testCountsTheEntriesWhoseLinesDoNotBalance(): void
    {
        $groups = [
            // 1 200,00 + 240,00 against 1 440,00: balanced.
            new GridGroup('a', null, '2026-03-02', 'FA1', [new GridLine('601000', '', 'Achat', 120000), new GridLine('445660', '', 'TVA', 24000), new GridLine('401000', '401SCIE', 'Scierie', 0, 144000)]),
            // 1 200,00 against 1 440,00: left unbalanced.
            new GridGroup('b', null, '2026-03-03', 'FA2', [new GridLine('601000', '', 'Achat', 120000), new GridLine('401000', '401SCIE', 'Scierie', 0, 144000)]),
            // One line typed, no counterpart yet.
            new GridGroup('c', 12, '2026-03-04', 'FA3', [new GridLine('606100', '', 'Fournitures', 4590)]),
            // Nothing typed.
            new GridGroup('d', null, null, '', [new GridLine()]),
        ];

        self::assertSame(2, PendingBalance::unbalanced($groups, false));
        self::assertSame(0, PendingBalance::unbalanced($groups, true), 'En banque et en caisse, la contrepartie est automatique.');
    }
}
