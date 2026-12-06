<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Service\Accounting\Fec\Import\FecImportEntry;

/**
 * « Le départ » of a Sage deposit (conception § 15), a pure function: the export carries the whole
 * exercise - the à-nouveaux and the entries the dossier of departure already held, then the
 * student's -, and each of its entries, once its codes are the dossier's, is paired one for one
 * with an entry of the copy: the same journal, the same day, the same nets per account and third
 * party - a third party counted on a collective account only: on another, the account says who it
 * is, and the FEC (Peyra's own, FecExport) names none -; between two candidates the same pièce comes
 * first, then the copy's order. A file entry
 * paired is « déjà dans le dossier de départ », one left over is added; a copy entry left over, in
 * an exercise one of the file's entries falls in, is « absente de l'export » (Sage exports one
 * exercise: the entries of another are not missing from it).
 *
 * **The à-nouveaux go as a block**: the entries of an à-nouveaux journal of the dossier dated the
 * first day of an exercise are compared by the sum of their nets with the copy's of that journal and
 * day - Sage may split the opening balance otherwise. Equal, they are all present; else they are
 * paired one by one like any other.
 *
 * @phpstan-type CopyEntry array{journal: string, date: string, document: string, lines: list<array{account: string, thirdParty: ?string, debit: int, credit: int}>}
 */
final class SageStartMatch
{
    /**
     * @param array<int, FecImportEntry> $entries the file's entries after correspondence, by their index in the file
     * @param array<int, CopyEntry>      $copy    the copy's entries, by id, in their order
     */
    public static function split(array $entries, array $copy, DossierPlan $plan): SageStartSplit
    {
        $openingJournals = $plan->openingJournals();
        $starts = $plan->exerciseStarts();
        $isOpening = static fn (string $journal, string $day): bool => \in_array($journal, $openingJournals, true) && \in_array($day, $starts, true);
        $netKey = static fn (string $account, ?string $thirdParty): string => $account."\0".(true === $plan->account($account)?->collective ? ($thirdParty ?? '') : '');

        $fileNets = [];
        $fileBlocks = [];
        foreach ($entries as $index => $entry) {
            $nets = [];
            foreach ($entry->lines as $line) {
                $key = $netKey($line->account, $line->thirdParty);
                $nets[$key] = ($nets[$key] ?? 0) + $line->debit->cents - $line->credit->cents;
            }
            $fileNets[$index] = $nets;
            $day = $entry->date->format('Y-m-d');
            if ($isOpening($entry->journal, $day)) {
                $fileBlocks[$entry->journal."\0".$day][] = $index;
            }
        }
        $copyNets = [];
        $copyBlocks = [];
        foreach ($copy as $id => $entry) {
            $nets = [];
            foreach ($entry['lines'] as $line) {
                $key = $netKey($line['account'], $line['thirdParty']);
                $nets[$key] = ($nets[$key] ?? 0) + $line['debit'] - $line['credit'];
            }
            $copyNets[$id] = $nets;
            if ($isOpening($entry['journal'], $entry['date'])) {
                $copyBlocks[$entry['journal']."\0".$entry['date']][] = $id;
            }
        }

        $present = [];
        $taken = [];
        foreach ($fileBlocks as $block => $indexes) {
            $ids = $copyBlocks[$block] ?? [];
            if ([] === $ids) {
                continue;
            }
            $fileSum = self::sum(array_map(static fn (int $index): array => $fileNets[$index], $indexes));
            $copySum = self::sum(array_map(static fn (int $id): array => $copyNets[$id], $ids));
            if ($fileSum === $copySum) {
                foreach ($indexes as $index) {
                    $present[$index] = true;
                }
                foreach ($ids as $id) {
                    $taken[$id] = true;
                }
            }
        }

        $byKey = [];
        foreach ($copy as $id => $entry) {
            if (!isset($taken[$id])) {
                $byKey[self::key($entry['journal'], $entry['date'], $copyNets[$id])][] = $id;
            }
        }
        $added = [];
        foreach ($entries as $index => $entry) {
            if (isset($present[$index])) {
                continue;
            }
            $key = self::key($entry->journal, $entry->date->format('Y-m-d'), $fileNets[$index]);
            $candidates = $byKey[$key] ?? [];
            if ([] === $candidates) {
                $added[] = $index;
                continue;
            }
            $chosen = 0;
            foreach ($candidates as $position => $id) {
                if (self::piece($copy[$id]['document']) === self::piece($entry->document)) {
                    $chosen = $position;
                    break;
                }
            }
            $taken[$candidates[$chosen]] = true;
            array_splice($candidates, $chosen, 1);
            $byKey[$key] = $candidates;
            $present[$index] = true;
        }

        $presentIndexes = array_values(array_filter(array_keys($entries), static fn (int $index): bool => isset($present[$index])));
        // Sage exports one exercise: a copy entry of an exercise the file does not reach (the
        // reprise of a closed year) is not « absente de l'export ».
        $exported = [];
        foreach ($entries as $entry) {
            $exercise = $plan->exerciseAt($entry->date);
            if (null !== $exercise) {
                $exported[$exercise->code] = $exercise;
            }
        }
        $reached = static function (string $day) use ($exported): bool {
            foreach ($exported as $exercise) {
                if ($exercise->contains(new \DateTimeImmutable($day))) {
                    return true;
                }
            }

            return false;
        };
        $absent = array_values(array_filter(array_keys($copy), static fn (int $id): bool => !isset($taken[$id]) && $reached($copy[$id]['date'])));

        return new SageStartSplit($presentIndexes, $added, $absent);
    }

    /**
     * The nets of several entries added up, accounts at zero left out, in a stable order.
     *
     * @param list<array<string, int>> $entries
     *
     * @return array<string, int>
     */
    private static function sum(array $entries): array
    {
        $sum = [];
        foreach ($entries as $nets) {
            foreach ($nets as $key => $net) {
                $sum[$key] = ($sum[$key] ?? 0) + $net;
            }
        }
        $sum = array_filter($sum, static fn (int $net): bool => 0 !== $net);
        ksort($sum, \SORT_STRING);

        return $sum;
    }

    /** @param array<string, int> $nets */
    private static function key(string $journal, string $day, array $nets): string
    {
        return $journal."\0".$day."\0".json_encode(self::sum([$nets]), \JSON_THROW_ON_ERROR);
    }

    private static function piece(string $document): string
    {
        return mb_strtoupper(trim($document));
    }
}
