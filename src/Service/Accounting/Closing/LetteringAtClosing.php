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
     * The letter groups shared between the exercise closing and a later one - « A sur 401000 · F0012 » -:
     * the closing would leave the later lines lettered with lines it no longer reads, so it refuses them.
     *
     * @param list<array{account: string, thirdParty: string, letter: string, closing: bool}> $lettered the lettered lines of every open exercise
     *
     * @return list<string>
     */
    public static function crossing(array $lettered): array
    {
        $sides = [];
        $names = [];
        foreach ($lettered as $line) {
            $key = $line['account'].'|'.$line['thirdParty'].'|'.mb_strtoupper($line['letter']);
            $sides[$key][$line['closing'] ? 'in' : 'out'] = true;
            $names[$key] = \sprintf('%s sur %s%s', mb_strtoupper($line['letter']), $line['account'], '' === $line['thirdParty'] ? '' : ' · '.$line['thirdParty']);
        }
        $crossing = [];
        foreach ($sides as $key => $side) {
            if (isset($side['in'], $side['out'])) {
                $crossing[] = $names[$key];
            }
        }
        sort($crossing);

        return $crossing;
    }
}
