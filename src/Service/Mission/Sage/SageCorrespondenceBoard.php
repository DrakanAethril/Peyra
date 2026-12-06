<?php

declare(strict_types=1);

namespace App\Service\Mission\Sage;

use App\Entity\Mission\SageDeposit;
use App\Enum\Mission\SageCodeKind;
use App\Enum\Mission\SageMatch;

/**
 * « Correspondances Sage » of a mission (lot 8, step 8.5; conception § 15) - a pure reading of the
 * `codes` the latest deposit of each copy kept in its report and of the decisions the teacher
 * imposed: one row per code met, what the rule proposes, the decision, how many deposits use the
 * code; and how many deposits would read otherwise if they were made again today (the banner of
 * « Réimporter »). A deposit whose report carries no `codes` is not counted.
 *
 * @phpstan-import-type DepositReport from SageDeposit
 */
final class SageCorrespondenceBoard
{
    /**
     * @param list<DepositReport> $reports   the report of the latest deposit of each copy
     * @param list<SageDecision>  $decisions what the teacher imposed
     */
    public static function of(array $reports, array $decisions): SageCorrespondenceReading
    {
        $decided = [];
        foreach ($decisions as $decision) {
            $decided[$decision->kind->value][$decision->code] = $decision->target;
        }

        /** @var array<string, array{kind: SageCodeKind, code: string, label: string, rule: SageMatch, ruleTarget: ?string, deposits: int}> $rows */
        $rows = [];
        $stale = 0;
        foreach ($reports as $report) {
            $differs = false;
            foreach ($report['codes'] ?? [] as $code) {
                $kind = SageCodeKind::from($code['kind']);
                $key = $kind->value.'#'.$code['code'];
                if (!isset($rows[$key])) {
                    $rows[$key] = ['kind' => $kind, 'code' => $code['code'], 'label' => $code['label'], 'rule' => SageMatch::from($code['rule']), 'ruleTarget' => $code['ruleTarget'], 'deposits' => 0];
                }
                ++$rows[$key]['deposits'];
                $applied = SageMatch::Decided->value === $code['applied'] ? $code['appliedTarget'] : null;
                if (($decided[$kind->value][$code['code']] ?? null) !== $applied) {
                    $differs = true;
                }
            }
            if ($differs) {
                ++$stale;
            }
        }

        $order = array_flip(array_map(static fn (SageCodeKind $kind): string => $kind->value, SageCodeKind::cases()));
        uasort($rows, static fn (array $a, array $b): int => $order[$a['kind']->value] <=> $order[$b['kind']->value] ?: strcmp($a['code'], $b['code']));

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = new SageCorrespondenceLine($row['kind'], $row['code'], $row['label'], $row['rule'], $row['ruleTarget'], $decided[$row['kind']->value][$row['code']] ?? null, $row['deposits']);
        }

        return new SageCorrespondenceReading($lines, $stale);
    }
}
