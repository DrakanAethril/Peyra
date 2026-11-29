<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

/**
 * What the lettering says before an exercise closes (step 3.8), pure. A lettering key is an account and
 * its third party (« 401000 · F0012 »); letters compare whatever their case (a small letter is a partial
 * group of the same lettering).
 */
final class LetteringAtClosing
{
    /**
     * The keys whose lines without a letter settle each other - two or more, summing to zero -: what the
     * control « Lettrage » counts.
     *
     * @param list<ClosingLine> $lines the validated lines of the lettrable accounts in the exercise
     */
    public static function keysToLetter(array $lines): int
    {
        $sums = [];
        $counts = [];
        foreach ($lines as $line) {
            if (null !== $line->letter) {
                continue;
            }
            $key = $line->account.'|'.$line->thirdParty;
            $sums[$key] = ($sums[$key] ?? 0) + $line->debit->cents - $line->credit->cents;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return \count(array_filter($sums, static fn (int $sum, string $key): bool => 0 === $sum && $counts[$key] >= 2, \ARRAY_FILTER_USE_BOTH));
    }

    /**
     * The letter groups shared between the exercise closing and a later one, « 401000|F0012|A » - a
     * December invoice lettered with its January payment while both exercises are open: the closing
     * carries their lines of the closing exercise with their letter (OpeningEntries), so that the group
     * stays whole in the next one (review 3.9; 3.8 refused the closing instead).
     *
     * @param list<array{account: string, thirdParty: string, letter: string, closing: bool}> $lettered the lettered lines of every open exercise
     *
     * @return list<string>
     */
    public static function crossingKeys(array $lettered): array
    {
        $sides = [];
        foreach ($lettered as $line) {
            $sides[$line['account'].'|'.$line['thirdParty'].'|'.mb_strtoupper($line['letter'])][$line['closing'] ? 'in' : 'out'] = true;
        }
        $crossing = array_keys(array_filter($sides, static fn (array $side): bool => isset($side['in'], $side['out'])));
        sort($crossing);

        return $crossing;
    }
}
