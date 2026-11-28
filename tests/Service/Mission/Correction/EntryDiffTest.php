<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Enum\Mission\GapType;
use App\Service\Mission\Correction\EntryComparator;
use App\Service\Mission\Correction\EntryDiff;
use PHPUnit\Framework\TestCase;

/** « Attendu » face à « Saisi » (step 2.11b), on the gaps EntryComparator finds. */
final class EntryDiffTest extends TestCase
{
    /** Maquette 7: the port (85,00) posted with the materials - 601000 too high, 624100 missing. */
    public function testThePortPostedWithTheMaterials(): void
    {
        $expected = [
            self::line('601000', null, 262_200, 0),
            self::line('624100', null, 8_500, 0),
            self::line('445660', null, 54_140, 0),
            self::line('401000', 'F0001', 0, 324_840),
        ];
        $found = [
            self::line('601000', null, 270_700, 0),
            self::line('445660', null, 54_140, 0),
            self::line('401000', 'F0001', 0, 324_840),
        ];
        $rows = self::rows($expected, $found, []);

        self::assertSame([
            ['601000', '601000', '+ 85,00', 'amount'],
            ['624100', null, 'Ligne absente', 'amount'],
            ['445660', '445660', 'Conforme', null],
            ['401000', '401000', 'Conforme', null],
        ], $rows);
    }

    public function testAnAccountAnEquivalentAccountAndALineInExcess(): void
    {
        $expected = [self::line('607000', null, 10_000, 0), self::line('445660', null, 2_000, 0), self::line('401000', 'F0001', 0, 12_000)];
        $found = [self::line('601000', null, 10_000, 0), self::line('445661', null, 2_000, 0), self::line('401000', 'F0001', 0, 12_500), self::line('658000', null, 500, 0)];

        self::assertSame([
            ['607000', '601000', 'Compte', 'account'],
            ['445660', '445661', 'Admis', null],
            ['401000', '401000', '+ 5,00', 'amount'],
            [null, '658000', 'Ligne en trop', null],
        ], self::rows($expected, $found, [['445660', '445661']]));
    }

    /**
     * @param list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int}> $expected
     * @param list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int}> $found
     * @param list<list<string>>                                                                         $equivalent
     *
     * @return list<array{0: ?string, 1: ?string, 2: string, 3: ?string}>
     */
    private static function rows(array $expected, array $found, array $equivalent): array
    {
        $comparison = EntryComparator::compare(
            [['journal' => 'ACH', 'date' => '2026-03-12', 'document' => 'FA-1', 'lines' => $expected]],
            [7 => ['journal' => 'ACH', 'date' => '2026-03-12', 'document' => 'FA-1', 'lines' => $found]],
            $equivalent,
            0,
        );
        $gaps = array_values(array_filter($comparison->gapsOf(0), static fn ($gap): bool => null !== $gap->account && GapType::ExtraEntry !== $gap->type));

        return array_map(static fn (array $row): array => [$row['expected']['account'] ?? null, $row['found']['account'] ?? null, $row['pill'], $row['fault']], EntryDiff::rows($expected, $found, $gaps, $equivalent));
    }

    /** @return array{account: string, thirdParty: ?string, label: string, debit: int, credit: int} */
    private static function line(string $account, ?string $party, int $debit, int $credit): array
    {
        return ['account' => $account, 'thirdParty' => $party, 'label' => 'Ligne', 'debit' => $debit, 'credit' => $credit];
    }
}
