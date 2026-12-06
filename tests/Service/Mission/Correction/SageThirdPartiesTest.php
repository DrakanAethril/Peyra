<?php

declare(strict_types=1);

namespace App\Tests\Service\Mission\Correction;

use App\Service\Mission\Correction\DossierComparison;
use App\Service\Mission\Correction\EntryComparator;
use App\Service\Mission\Correction\MissionStarts;
use PHPUnit\Framework\TestCase;

/**
 * What a Sage copy's correction reads otherwise than a Peyra copy's (step 8.7), on cases written by
 * hand: a third party counts on a collective account only - Peyra's FEC names none on a general
 * account, so the dossier Sage was prepared from lacks them there -, and a second mission on Sage
 * starts from the copy and the previous deposit together.
 */
final class SageThirdPartiesTest extends TestCase
{
    public function testAThirdPartyOnAGeneralAccountIsNoGapOnSage(): void
    {
        // The answer key names the associate on 455100; Sage's export, prepared from Peyra's FEC, cannot.
        $expected = [['journal' => 'BQ1', 'date' => '2026-04-15', 'document' => 'RLV4', 'lines' => [
            ['account' => '455100', 'thirdParty' => 'A0001', 'debit' => 0, 'credit' => 150000],
            ['account' => '512100', 'thirdParty' => null, 'debit' => 150000, 'credit' => 0],
        ]]];
        $submitted = [7 => ['journal' => 'BQ1', 'date' => '2026-04-15', 'document' => 'RLV4', 'lines' => [
            ['account' => '512100', 'thirdParty' => null, 'debit' => 150000, 'credit' => 0],
            ['account' => '455100', 'thirdParty' => null, 'debit' => 0, 'credit' => 150000],
        ]]];

        // Compared as a Peyra copy is: a gap of third party.
        self::assertSame(['third_party'], array_map(static fn ($gap): string => $gap->type->value, EntryComparator::compare($expected, $submitted, [], 0)->gaps));

        // Read as a Sage copy: the third party kept on the collectives only, on both sides.
        $collective = ['401000', '411000'];
        $onSage = static fn (array $entry): array => ['lines' => DossierComparison::thirdPartiesOn($entry['lines'], $collective)] + $entry;
        self::assertSame([], EntryComparator::compare(array_map($onSage, $expected), array_map($onSage, $submitted), [], 0)->gaps);

        // A wrong supplier on a collective still is a gap.
        $supplier = [['journal' => 'ACH', 'date' => '2026-04-06', 'document' => 'FA1', 'lines' => [
            ['account' => '601000', 'thirdParty' => null, 'debit' => 1000, 'credit' => 0],
            ['account' => '401000', 'thirdParty' => 'F0001', 'debit' => 0, 'credit' => 1000],
        ]]];
        $other = [3 => ['journal' => 'ACH', 'date' => '2026-04-06', 'document' => 'FA1', 'lines' => [
            ['account' => '601000', 'thirdParty' => null, 'debit' => 1000, 'credit' => 0],
            ['account' => '401000', 'thirdParty' => 'F0022', 'debit' => 0, 'credit' => 1000],
        ]]];
        self::assertSame(['third_party'], array_map(static fn ($gap): string => $gap->type->value, EntryComparator::compare(array_map($onSage, $supplier), array_map($onSage, $other), [], 0)->gaps));

        // No account named: every line as it is (a Peyra copy).
        self::assertSame($expected[0]['lines'], DossierComparison::thirdPartiesOn($expected[0]['lines'], null));
    }

    public function testTheStartOfASecondMissionOnSageHoldsTheCopyAndThePreviousDeposit(): void
    {
        // The copy: the opening and two drafts alike; the deposit: the same, then two purchases (one of them twice).
        self::assertSame(['an', 'd', 'd', 'p1', 'p2', 'p2'], MissionStarts::union(['an', 'd', 'd'], ['an', 'd', 'd', 'p1', 'p2', 'p2']));
        // Each fingerprint as many times as the more of the two holds it.
        self::assertSame(['an', 'd', 'd', 'x', 'p1'], MissionStarts::union(['an', 'd', 'd', 'x'], ['d', 'an', 'p1']));
        self::assertSame(['a'], MissionStarts::union([], ['a']));
    }
}
