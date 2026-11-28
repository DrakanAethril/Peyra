<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use Brick\Math\BigDecimal;

/**
 * The text of a ventilation (lot 5, step 5.1) - what the grid's Analytique cell, a ventilation by
 * default and a key are written in - read by a pure function over the dossier's codes:
 *
 * - tokens separated by spaces: `SECTION:taux` (« ATELIER:80 », « POSE:12,5 »), `SECTION` alone
 *   (the rest of its axis, 100 % when it is the only one), or a key's code (its sections, at its
 *   rates; a key holds sections only);
 * - each axis is shared out independently and holds 100 % at most; a section is named once;
 * - a code starts with a capital, then capitals, digits or « _ », 20 at most (never all digits:
 *   an array key of digits would become an integer).
 *
 * An axis that holds less than 100 % leaves the rest of the line unventilated (AnalyticCompleteness
 * says it at the assistance level of the dossier).
 */
final class AnalyticSpec
{
    public const string CODE_PATTERN = '[A-Z][A-Z0-9_]{0,19}';

    /**
     * @param array<string, string> $sectionAxes by section code, its axis's code
     * @param array<string, string> $keySpecs    by key code, its ventilation
     */
    public static function resolve(string $text, array $sectionAxes, array $keySpecs = [], bool $keysAllowed = true): AnalyticSpecResult
    {
        $tokens = preg_split('/\s+/', mb_strtoupper(trim($text)), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        /** @var list<array{section: string, axis: string, rate: ?BigDecimal}> $items */
        $items = [];
        foreach ($tokens as $token) {
            if (1 !== preg_match('/^('.self::CODE_PATTERN.')(?::(\d{1,3}(?:[.,]\d{1,4})?))?$/', $token, $match)) {
                return AnalyticSpecResult::refused(\sprintf('« %s » ne se lit pas : écrivez SECTION, SECTION:taux ou le code d’une clé.', $token));
            }
            $code = $match[1];
            $rate = isset($match[2]) && '' !== $match[2] ? BigDecimal::of(str_replace(',', '.', $match[2])) : null;
            if (\array_key_exists($code, $keySpecs)) {
                if (!$keysAllowed) {
                    return AnalyticSpecResult::refused(\sprintf('Une clé se compose de sections : %s est une clé.', $code));
                }
                if (null !== $rate) {
                    return AnalyticSpecResult::refused(\sprintf('La clé %s s’applique entière : écrivez %s sans taux.', $code, $code));
                }
                $key = self::resolve($keySpecs[$code], $sectionAxes, $keySpecs, false);
                if (null !== $key->error) {
                    return AnalyticSpecResult::refused(\sprintf('La clé %s ne se lit pas : %s', $code, $key->error));
                }
                foreach ($key->shares as $share) {
                    $items[] = ['section' => $share->section, 'axis' => $share->axis, 'rate' => $share->rate];
                }
                continue;
            }
            if (!\array_key_exists($code, $sectionAxes)) {
                return AnalyticSpecResult::refused(\sprintf('%s n’est ni une section ni une clé du dossier.', $code));
            }
            if (null !== $rate && ($rate->isZero() || $rate->isGreaterThan(100))) {
                return AnalyticSpecResult::refused(\sprintf('Le taux de %s est compris entre 0 et 100 %% : %s.', $code, $match[2]));
            }
            $items[] = ['section' => $code, 'axis' => $sectionAxes[$code], 'rate' => $rate];
        }

        $seen = [];
        $explicit = [];
        $bare = [];
        foreach ($items as $item) {
            if (isset($seen[$item['section']])) {
                return AnalyticSpecResult::refused(\sprintf('La section %s est nommée deux fois.', $item['section']));
            }
            $seen[$item['section']] = true;
            $axis = $item['axis'];
            if (null === $item['rate']) {
                if (isset($bare[$axis])) {
                    return AnalyticSpecResult::refused(\sprintf('%s et %s sont sur l’axe %s sans taux : une seule section prend le reste de l’axe.', $bare[$axis], $item['section'], $axis));
                }
                $bare[$axis] = $item['section'];
            } else {
                $explicit[$axis] = ($explicit[$axis] ?? BigDecimal::zero())->plus($item['rate']);
            }
        }
        foreach ($explicit as $axis => $total) {
            if ($total->isGreaterThan(100)) {
                return AnalyticSpecResult::refused(\sprintf('L’axe %s dépasse 100 %% : %s %%.', $axis, self::rate($total)));
            }
            if (isset($bare[$axis]) && $total->isEqualTo(100)) {
                return AnalyticSpecResult::refused(\sprintf('Il ne reste rien de l’axe %s pour %s : les autres sections en font déjà 100 %%.', $axis, $bare[$axis]));
            }
        }

        $shares = [];
        foreach ($items as $item) {
            $rate = $item['rate'] ?? BigDecimal::of(100)->minus($explicit[$item['axis']] ?? BigDecimal::zero());
            $shares[] = new AnalyticShare($item['section'], $item['axis'], $rate);
        }

        return new AnalyticSpecResult($shares);
    }

    /**
     * The shares written back: « ATELIER » for 100 %, else « ATELIER:80 », « POSE:12,5 ».
     *
     * @param list<AnalyticShare> $shares
     */
    public static function write(array $shares): string
    {
        return implode(' ', array_map(static fn (AnalyticShare $share): string => $share->rate->isEqualTo(100) ? $share->section : $share->section.':'.self::rate($share->rate), $shares));
    }

    /**
     * The total of each axis named, by axis code in the order met.
     *
     * @param list<AnalyticShare> $shares
     *
     * @return array<string, BigDecimal>
     */
    public static function axisTotals(array $shares): array
    {
        $totals = [];
        foreach ($shares as $share) {
            $totals[$share->axis] = ($totals[$share->axis] ?? BigDecimal::zero())->plus($share->rate);
        }

        return $totals;
    }

    /** « 12,5 », « 80 », « 33,3333 ». */
    public static function rate(BigDecimal $rate): string
    {
        return str_replace('.', ',', (string) $rate->strippedOfTrailingZeros());
    }
}
