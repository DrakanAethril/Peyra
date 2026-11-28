<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\GapType;
use App\Enum\Shared\BadgeTone;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * « Attendu » face à « Saisi » for one entry of the correction screen (step 2.11b; maquette 7,
 * design-ui.md `Px:EntryDiff`), a pure function: both sides read as EntryComparator reads them - one
 * row per account and third party, its net - and paired on the same row: the same key, the key a gap
 * names (another account, another third party), else an equivalent account (« Admis »); a line on one
 * side only leaves a ghost on the other. Each row carries its pill (« Conforme », « Admis », « + 85,00 »,
 * « Compte », « Sens », « Tiers », « Ligne absente », « Ligne en trop ») and the cell at fault.
 *
 * @phpstan-type DiffLine array{account: string, thirdParty: ?string, label: string, debit: int, credit: int}
 * @phpstan-type DiffRow array{expected: ?DiffLine, found: ?DiffLine, pill: string, tone: BadgeTone, fault: ?string}
 */
final class EntryDiff
{
    /**
     * @param list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional?: bool}> $expected
     * @param list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int}>                  $found    every line of the student's entries paired with it
     * @param list<Gap>                                                                                                   $gaps     the gaps of that expected entry
     * @param list<list<string>>                                                                                          $equivalentAccounts
     *
     * @return list<DiffRow>
     */
    public static function rows(array $expected, array $found, array $gaps, array $equivalentAccounts): array
    {
        $canonical = EntryComparator::canonical($equivalentAccounts);
        $want = self::nets($expected);
        $have = self::nets($found);
        $used = [];
        $rows = [];
        foreach ($want as $key => $line) {
            $mine = array_values(array_filter($gaps, static fn (Gap $gap): bool => null !== $gap->account && $gap->account === $line['account'] && $gap->thirdParty === $line['thirdParty'] && GapType::ExtraLine !== $gap->type));
            $types = array_map(static fn (Gap $gap): GapType => $gap->type, $mine);
            if (\in_array(GapType::MissingLine, $types, true)) {
                $rows[] = self::row($line, null, 'Ligne absente', BadgeTone::Danger, 'amount');
                continue;
            }
            $account = $line['account'];
            $party = $line['thirdParty'];
            foreach ($mine as $gap) {
                if (GapType::Account === $gap->type && null !== $gap->found) {
                    $account = $gap->found;
                }
                if (GapType::ThirdParty === $gap->type) {
                    $party = $gap->found;
                }
            }
            $match = self::key($account, $party);
            if ([] === $mine && (!isset($have[$match]) || isset($used[$match]))) {
                $match = null;
                foreach ($have as $candidate => $other) {
                    if (!isset($used[$candidate]) && $other['thirdParty'] === $line['thirdParty'] && ($canonical[$other['account']] ?? $other['account']) === ($canonical[$line['account']] ?? $line['account'])) {
                        $match = $candidate;
                        break;
                    }
                }
            }
            if (null === $match || !isset($have[$match]) || isset($used[$match])) {
                $optional = $line['optional'];
                $rows[] = self::row($line, null, $optional ? 'Facultative' : 'Ligne absente', $optional ? BadgeTone::Info : BadgeTone::Danger, $optional ? null : 'amount');
                continue;
            }
            $used[$match] = true;
            $other = $have[$match];
            $rows[] = match (true) {
                \in_array(GapType::Side, $types, true) => self::row($line, $other, 'Sens', BadgeTone::Danger, 'amount'),
                \in_array(GapType::Amount, $types, true) => self::row($line, $other, self::difference($line, $other), BadgeTone::Danger, 'amount'),
                \in_array(GapType::Account, $types, true) => self::row($line, $other, 'Compte', BadgeTone::Danger, 'account'),
                \in_array(GapType::ThirdParty, $types, true) => self::row($line, $other, 'Tiers', BadgeTone::Danger, 'thirdParty'),
                $match === $key => self::row($line, $other, 'Conforme', BadgeTone::Success, null),
                default => self::row($line, $other, 'Admis', BadgeTone::Info, null),
            };
        }
        foreach ($have as $key => $other) {
            if (!isset($used[$key])) {
                $rows[] = self::row(null, $other, 'Ligne en trop', BadgeTone::Warning, null);
            }
        }

        return $rows;
    }

    /**
     * @param list<array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional?: bool}> $lines
     *
     * @return array<string, array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional: bool}>
     */
    private static function nets(array $lines): array
    {
        $nets = [];
        foreach ($lines as $line) {
            $key = self::key($line['account'], $line['thirdParty']);
            $net = ($nets[$key]['net'] ?? 0) + $line['debit'] - $line['credit'];
            $nets[$key] = ['account' => $line['account'], 'thirdParty' => $line['thirdParty'], 'label' => $nets[$key]['label'] ?? $line['label'], 'net' => $net, 'optional' => ($nets[$key]['optional'] ?? true) && ($line['optional'] ?? false)];
        }
        $rows = [];
        foreach ($nets as $key => $line) {
            if (0 === $line['net']) {
                continue;
            }
            $rows[$key] = ['account' => $line['account'], 'thirdParty' => $line['thirdParty'], 'label' => $line['label'], 'debit' => max(0, $line['net']), 'credit' => max(0, -$line['net']), 'optional' => $line['optional']];
        }

        return $rows;
    }

    private static function key(string $account, ?string $party): string
    {
        return $account.'|'.($party ?? '');
    }

    /**
     * « + 85,00 »: how much more (or less) the student wrote on that line, on its own side.
     *
     * @param array{debit: int, credit: int} $want
     * @param array{debit: int, credit: int} $have
     */
    private static function difference(array $want, array $have): string
    {
        $difference = ($have['debit'] + $have['credit']) - ($want['debit'] + $want['credit']);

        return ($difference >= 0 ? '+ ' : '− ').FrenchFormat::amount(Money::cents(abs($difference)));
    }

    /**
     * @param array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional?: bool}|null $expected
     * @param array{account: string, thirdParty: ?string, label: string, debit: int, credit: int, optional?: bool}|null $found
     *
     * @return DiffRow
     */
    private static function row(?array $expected, ?array $found, string $pill, BadgeTone $tone, ?string $fault): array
    {
        $line = static fn (?array $one): ?array => null === $one ? null : ['account' => $one['account'], 'thirdParty' => $one['thirdParty'], 'label' => $one['label'], 'debit' => $one['debit'], 'credit' => $one['credit']];

        return ['expected' => $line($expected), 'found' => $line($found), 'pill' => $pill, 'tone' => $tone, 'fault' => $fault];
    }
}
