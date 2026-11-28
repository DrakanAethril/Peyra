<?php

declare(strict_types=1);

namespace App\Service\Mission\Correction;

use App\Enum\Mission\GapType;

/**
 * The compared correction of entries (conception § 6, step 2.11a), a pure function over primitives:
 * the entries the answer key expects × the student's entries → typed gaps.
 *
 * - **Pairing, by the pièce first**: the pièce reference read without case, spaces nor punctuation
 *   (« fa-2603 0112 » is « FA-2603-0112 »). An expected entry alone on its pièce takes every entry
 *   of the student on it - an entry split in two, a wrong entry reversed then written again, are
 *   one; several expected entries on one pièce take one entry each, the same journal, then the same
 *   total, then a date in the window first. **Then by third parties and total**: the same third
 *   parties on the lines and the same total of debits, the same journal first (required when no
 *   third party is named), then the nearest date. What is left is missing, or in excess.
 * - **An entry is compared by its lines' net per account and third party** (debit positive): the
 *   order of the lines, their labels, a line cut in two, a reversal that cancels do not count. The
 *   accounts of a group of `equivalentAccounts` are one account. A line marked `optional` may be
 *   missing: its account's net may be the whole or the whole without it.
 * - **The gaps of a paired entry**: the journal, the date beyond `dateWindowDays` of the expected
 *   one, then line by line - the same account and third party with another net (the side when the
 *   sign differs, else the amount), the same net on the same account with another third party, on
 *   another account (the account; the third party too when it differs), a line missing, a line in
 *   excess -, in the order of the expected lines, lines in excess last.
 *
 * @phpstan-type ComparedLine array{account: string, thirdParty: ?string, debit: int, credit: int, optional?: bool}
 * @phpstan-type ComparedEntry array{journal: string, date: string, document: string, lines: list<ComparedLine>}
 */
final class EntryComparator
{
    /**
     * @param list<ComparedEntry>      $expected           the answer key's entries, in its order
     * @param array<int, ComparedEntry> $submitted          the student's entries, by id
     * @param list<list<string>>       $equivalentAccounts groups of account numbers accepted for one another
     */
    public static function compare(array $expected, array $submitted, array $equivalentAccounts, int $dateWindowDays): EntryComparison
    {
        $canonical = self::canonical($equivalentAccounts);
        $left = array_fill_keys(array_keys($submitted), true);
        /** @var array<int, array{0: list<int>, 1: string}> $pairs */
        $pairs = [];

        // 1. By the pièce.
        $expectedByPiece = [];
        foreach ($expected as $index => $entry) {
            $piece = self::piece($entry['document']);
            if ('' !== $piece) {
                $expectedByPiece[$piece][] = $index;
            }
        }
        $submittedByPiece = [];
        foreach ($submitted as $id => $entry) {
            $piece = self::piece($entry['document']);
            if ('' !== $piece) {
                $submittedByPiece[$piece][] = $id;
            }
        }
        foreach ($expectedByPiece as $piece => $indexes) {
            $pool = $submittedByPiece[$piece] ?? [];
            if ([] === $pool) {
                continue;
            }
            if (1 === \count($indexes)) {
                $pairs[$indexes[0]] = [$pool, EntryMatch::BY_PIECE];
                foreach ($pool as $id) {
                    unset($left[$id]);
                }
                continue;
            }
            foreach ($indexes as $index) {
                $best = null;
                $bestScore = -1;
                foreach ($pool as $id) {
                    $score = ($submitted[$id]['journal'] === $expected[$index]['journal'] ? 4 : 0)
                        + (self::total($submitted[$id]['lines']) === self::total($expected[$index]['lines']) ? 2 : 0)
                        + (self::withinWindow($expected[$index]['date'], $submitted[$id]['date'], $dateWindowDays) ? 1 : 0);
                    if ($score > $bestScore) {
                        [$best, $bestScore] = [$id, $score];
                    }
                }
                if (null === $best) {
                    break;
                }
                $pairs[$index] = [[$best], EntryMatch::BY_PIECE];
                $pool = array_values(array_diff($pool, [$best]));
                unset($left[$best]);
            }
        }

        // 2. By third parties and total.
        foreach ($expected as $index => $entry) {
            if (isset($pairs[$index])) {
                continue;
            }
            $parties = self::parties($entry['lines']);
            $total = self::total($entry['lines']);
            $best = null;
            $bestRank = null;
            foreach (array_keys($left) as $id) {
                $candidate = $submitted[$id];
                if (self::parties($candidate['lines']) !== $parties || self::total($candidate['lines']) !== $total) {
                    continue;
                }
                $sameJournal = $candidate['journal'] === $entry['journal'];
                if ([] === $parties && !$sameJournal) {
                    continue;
                }
                $rank = [$sameJournal ? 0 : 1, self::days($entry['date'], $candidate['date']) ?? \PHP_INT_MAX];
                if (null === $bestRank || $rank < $bestRank) {
                    [$best, $bestRank] = [$id, $rank];
                }
            }
            if (null !== $best) {
                $pairs[$index] = [[$best], EntryMatch::BY_THIRD_PARTY_AND_AMOUNT];
                unset($left[$best]);
            }
        }

        // 3. The gaps, in the answer key's order, then the entries in excess.
        $matches = [];
        $gaps = [];
        foreach ($expected as $index => $entry) {
            if (!isset($pairs[$index])) {
                $gaps[] = new Gap(GapType::MissingEntry, $index, []);
                continue;
            }
            [$ids, $by] = $pairs[$index];
            $matches[] = new EntryMatch($index, $ids, $by);
            $mine = array_map(static fn (int $id): array => $submitted[$id], $ids);
            array_push($gaps, ...self::entryGaps($index, $entry, $ids, $mine, $canonical, $dateWindowDays));
        }
        foreach (array_keys($left) as $id) {
            $gaps[] = new Gap(GapType::ExtraEntry, null, [$id]);
        }

        return new EntryComparison($matches, $gaps, \count($expected));
    }

    /** A pièce reference as the pairing reads it: capitals and digits only. */
    public static function piece(string $document): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim($document)));
    }

    /**
     * @param ComparedEntry       $entry
     * @param list<int>           $ids
     * @param list<ComparedEntry> $mine
     * @param array<array-key, string> $canonical
     *
     * @return list<Gap>
     */
    private static function entryGaps(int $index, array $entry, array $ids, array $mine, array $canonical, int $window): array
    {
        $gaps = [];
        foreach ($mine as $submitted) {
            if ($submitted['journal'] !== $entry['journal']) {
                $gaps[] = new Gap(GapType::Journal, $index, $ids, null, null, $entry['journal'], $submitted['journal']);
                break;
            }
        }
        foreach ($mine as $submitted) {
            if (!self::withinWindow($entry['date'], $submitted['date'], $window)) {
                $gaps[] = new Gap(GapType::Date, $index, $ids, null, null, $entry['date'], $submitted['date']);
                break;
            }
        }

        // Nets per (account, third party): the expected ones with their optional part.
        /** @var array<string, array{account: string, canonical: string, thirdParty: ?string, net: int, optional: int, position: int}> $expectedNets */
        $expectedNets = [];
        foreach ($entry['lines'] as $line) {
            $key = self::key($line, $canonical);
            $net = $line['debit'] - $line['credit'];
            $expectedNets[$key] ??= ['account' => $line['account'], 'canonical' => $canonical[$line['account']] ?? $line['account'], 'thirdParty' => $line['thirdParty'], 'net' => 0, 'optional' => 0, 'position' => \count($expectedNets)];
            $expectedNets[$key]['net'] += $net;
            if ($line['optional'] ?? false) {
                $expectedNets[$key]['optional'] += $net;
            }
        }
        /** @var array<string, array{account: string, canonical: string, thirdParty: ?string, net: int}> $submittedNets */
        $submittedNets = [];
        foreach ($mine as $submitted) {
            foreach ($submitted['lines'] as $line) {
                $key = self::key($line, $canonical);
                $submittedNets[$key] ??= ['account' => $line['account'], 'canonical' => $canonical[$line['account']] ?? $line['account'], 'thirdParty' => $line['thirdParty'], 'net' => 0];
                $submittedNets[$key]['net'] += $line['debit'] - $line['credit'];
            }
        }

        $wanted = [];
        foreach ($expectedNets as $key => $net) {
            $found = $submittedNets[$key]['net'] ?? 0;
            if ($found === $net['net'] || (0 !== $net['optional'] && $found === $net['net'] - $net['optional'])) {
                unset($submittedNets[$key]);
                continue;
            }
            $wanted[$key] = $net;
        }
        $extra = array_filter($submittedNets, static fn (array $net): bool => 0 !== $net['net']);

        /** @var list<array{0: int, 1: Gap}> $lineGaps */
        $lineGaps = [];
        $gap = static function (GapType $type, array $want, ?string $expected, ?string $found) use ($index, $ids, &$lineGaps): void {
            $lineGaps[] = [$want['position'], new Gap($type, $index, $ids, $want['account'], $want['thirdParty'], $expected, $found)];
        };
        // The same account and third party, another net.
        foreach ($wanted as $key => $want) {
            if (isset($extra[$key])) {
                $found = $extra[$key]['net'];
                $gap(($want['net'] > 0) !== ($found > 0) ? GapType::Side : GapType::Amount, $want, (string) $want['net'], (string) $found);
                unset($wanted[$key], $extra[$key]);
            }
        }
        // The same net: another third party, another account, or both.
        foreach ([[true, false], [false, true], [false, false]] as [$sameAccount, $sameParty]) {
            foreach ($wanted as $key => $want) {
                foreach ($extra as $other => $found) {
                    if ($found['net'] !== $want['net'] || ($found['canonical'] === $want['canonical']) !== $sameAccount || ($found['thirdParty'] === $want['thirdParty']) !== $sameParty) {
                        continue;
                    }
                    if (!$sameAccount) {
                        $gap(GapType::Account, $want, $want['account'], $found['account']);
                    }
                    if (!$sameParty) {
                        $gap(GapType::ThirdParty, $want, $want['thirdParty'], $found['thirdParty']);
                    }
                    unset($wanted[$key], $extra[$other]);
                    break;
                }
            }
        }
        foreach ($wanted as $want) {
            if ($want['net'] !== $want['optional']) {
                $gap(GapType::MissingLine, $want, (string) $want['net'], null);
            }
        }
        usort($lineGaps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($lineGaps as [, $lineGap]) {
            $gaps[] = $lineGap;
        }
        foreach ($extra as $found) {
            $gaps[] = new Gap(GapType::ExtraLine, $index, $ids, $found['account'], $found['thirdParty'], null, (string) $found['net']);
        }

        return $gaps;
    }

    /**
     * @param ComparedLine             $line
     * @param array<array-key, string> $canonical
     */
    private static function key(array $line, array $canonical): string
    {
        return ($canonical[$line['account']] ?? $line['account']).'|'.($line['thirdParty'] ?? '');
    }

    /**
     * Each account of a group stands for the group's smallest number.
     *
     * @param list<list<string>> $groups
     *
     * @return array<array-key, string>
     */
    private static function canonical(array $groups): array
    {
        $canonical = [];
        foreach ($groups as $group) {
            $sorted = $group;
            sort($sorted, \SORT_STRING);
            foreach ($group as $account) {
                $canonical[$account] = $sorted[0];
            }
        }

        return $canonical;
    }

    /**
     * @param list<ComparedLine> $lines
     *
     * @return list<string> the third parties named, sorted
     */
    private static function parties(array $lines): array
    {
        $parties = [];
        foreach ($lines as $line) {
            if (null !== $line['thirdParty']) {
                $parties[$line['thirdParty']] = true;
            }
        }
        $parties = array_map('strval', array_keys($parties));
        sort($parties, \SORT_STRING);

        return $parties;
    }

    /** @param list<ComparedLine> $lines */
    private static function total(array $lines): int
    {
        return array_sum(array_map(static fn (array $line): int => $line['debit'], $lines));
    }

    private static function withinWindow(string $expected, string $found, int $window): bool
    {
        $days = self::days($expected, $found);

        return null !== $days && $days <= $window;
    }

    /** The days between two Y-m-d days; null when one is not a day. */
    private static function days(string $a, string $b): ?int
    {
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $a);
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $b);
        if (false === $from || false === $to) {
            return null;
        }
        $days = $from->diff($to)->days;

        return false === $days ? null : $days;
    }
}
