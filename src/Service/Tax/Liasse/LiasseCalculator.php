<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * The chain of the tax return's calculations, pure over whole euros (step 3.7b): every total of the
 * 2050 to 2053 adds the cases the millésime names (« -XX » subtracts one), totals of totals included,
 * whatever form they sit on (2053 HL adds the 2052's totals). The cases fed or typed come in, every
 * case of the forms goes out; a case named nowhere counts zero. The coherence controls compare sums
 * of the completed cases, the 2058-A's among them.
 */
final class LiasseCalculator
{
    /**
     * @param array<string, int> $entered the cases fed or typed, and any other case a control reads (the 2058-A's)
     *
     * @return array<string, int> every case of the forms, computed or given, plus the others given
     */
    public static function complete(LiasseForms $forms, array $entered): array
    {
        $sums = $forms->sums();
        $values = [];
        foreach ($forms->enteredCodes() as $code) {
            $values[$code] = $entered[$code] ?? 0;
        }
        foreach ($entered as $code => $value) {
            if (!isset($sums[$code])) {
                $values[$code] = $value;
            }
        }
        foreach (array_keys($sums) as $code) {
            self::value($code, $sums, $values, []);
        }

        return $values;
    }

    /**
     * @param array<string, int> $values the completed cases
     *
     * @return list<LiasseCheck> each control of the millésime on them
     */
    public static function checks(LiasseForms $forms, array $values): array
    {
        return array_map(static fn (LiasseControlRule $rule): LiasseCheck => new LiasseCheck($rule, self::sum($rule->left, $values), self::sum($rule->right, $values)), $forms->controls);
    }

    /**
     * Cases added, « -XX » subtracted.
     *
     * @param list<string>       $terms
     * @param array<string, int> $values
     */
    public static function sum(array $terms, array $values): int
    {
        $total = 0;
        foreach ($terms as $term) {
            $total += str_starts_with($term, '-') ? -($values[substr($term, 1)] ?? 0) : ($values[$term] ?? 0);
        }

        return $total;
    }

    /**
     * @param array<string, list<string>> $sums
     * @param array<string, int>          $values completed as the totals are reached
     * @param array<string, true>         $path   the totals being worked out, to refuse a loop
     */
    private static function value(string $code, array $sums, array &$values, array $path): int
    {
        if (\array_key_exists($code, $values)) {
            return $values[$code];
        }
        if (!isset($sums[$code])) {
            return 0;
        }
        if (isset($path[$code])) {
            throw new \LogicException(\sprintf('The total %s adds itself.', $code));
        }
        $path[$code] = true;
        $total = 0;
        foreach ($sums[$code] as $term) {
            $negative = str_starts_with($term, '-');
            $part = self::value($negative ? substr($term, 1) : $term, $sums, $values, $path);
            $total += $negative ? -$part : $part;
        }

        return $values[$code] = $total;
    }
}
