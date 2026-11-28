<?php

declare(strict_types=1);

namespace App\Service\Mission\Follow;

use App\Service\Accounting\Entry\GridGroup;

/**
 * « Écriture déséquilibrée laissée » (step 2.10, reported from step 1.4a), pure: the entries of a
 * person's pending work whose typed lines do not balance - debits and credits apart. In a bank or
 * cash journal the counterpart line is automatic (GridDrafts), so an entry there is never left
 * unbalanced. An entry with nothing typed is not one.
 */
final class PendingBalance
{
    /** @param list<GridGroup> $groups */
    public static function unbalanced(array $groups, bool $automaticCounterpart): int
    {
        if ($automaticCounterpart) {
            return 0;
        }
        $count = 0;
        foreach ($groups as $group) {
            $lines = $group->typedLines();
            if ([] === $lines) {
                continue;
            }
            $debit = array_sum(array_map(static fn ($line): int => $line->debit, $lines));
            $credit = array_sum(array_map(static fn ($line): int => $line->credit, $lines));
            if ($debit !== $credit) {
                ++$count;
            }
        }

        return $count;
    }
}
