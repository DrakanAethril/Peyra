<?php

declare(strict_types=1);

namespace App\Service\Accounting\Closing;

use App\Service\Accounting\Ledger\EntryLineDraft;
use App\Service\Accounting\Ledger\EntryRules;
use App\Service\Shared\Money;

/**
 * The à-nouveaux of the next exercise, read from the validated lines of the exercise closed (step 3.8),
 * pure:
 *
 * - classes 1 to 5 are carried, the balance sheet of the closing becoming the opening one;
 * - on a lettrable account, every line whose letter group does not balance within the exercise (a line
 *   not lettered, or lettered in part) is carried as it is - its side, its third party, its due date,
 *   its pièce in the label -, so that the next exercise letters and pays it; a group that balances is
 *   settled and carried by nobody;
 * - on any other account, one line per account and third party, for its balance;
 * - classes 6 and 7 make the result: a profit on 120000 (credit), a loss on 129000 (debit);
 * - classes 0, 8 and 9 are not carried: what they hold is `leftOut`, and the entry then does not
 *   balance (the caller refuses it).
 *
 * Lines come out by account, then third party, in the order the exercise wrote them.
 */
final class OpeningEntries
{
    public const string PROFIT_ACCOUNT = '120000';
    public const string LOSS_ACCOUNT = '129000';

    /** @param list<ClosingLine> $lines */
    public static function compute(array $lines, string $exerciseCode, string $balanceLabel): OpeningComputation
    {
        $result = Money::zero();
        $leftOut = Money::zero();
        $groups = [];
        foreach ($lines as $line) {
            if ($line->lettrable && null !== $line->letter && $line->classDigit() >= 1 && $line->classDigit() <= 5) {
                $key = self::key($line).'|'.mb_strtoupper($line->letter);
                $groups[$key] = ($groups[$key] ?? Money::zero())->plus($line->balance());
            }
        }

        /** @var array<string, list<EntryLineDraft>> $carried */
        $carried = [];
        /** @var array<string, Money> $balances */
        $balances = [];
        foreach ($lines as $line) {
            $class = $line->classDigit();
            if (6 === $class || 7 === $class) {
                $result = $result->minus($line->balance());
                continue;
            }
            if ($class < 1 || $class > 5) {
                $leftOut = $leftOut->plus($line->balance());
                continue;
            }
            $key = self::key($line);
            if ($line->lettrable) {
                if (null !== $line->letter && $groups[$key.'|'.mb_strtoupper($line->letter)]->isZero()) {
                    continue;
                }
                if ($line->debit->isZero() && $line->credit->isZero()) {
                    continue;
                }
                $carried[$key][] = new EntryLineDraft($line->account, $line->thirdParty, self::label($line), $line->debit, $line->credit, $line->dueDate);
                continue;
            }
            $balances[$key] = ($balances[$key] ?? Money::zero())->plus($line->balance());
        }
        foreach ($balances as $key => $balance) {
            if ($balance->isZero()) {
                continue;
            }
            [$account, $thirdParty] = explode('|', $key, 2);
            $carried[$key][] = $balance->isPositive()
                ? EntryLineDraft::debit($account, $balance, $balanceLabel, $thirdParty)
                : EntryLineDraft::credit($account, $balance->negated(), $balanceLabel, $thirdParty);
        }
        ksort($carried, \SORT_STRING);
        $out = array_merge(...array_values($carried));
        if (!$result->isZero()) {
            $label = 'Résultat de l’exercice '.$exerciseCode;
            $out[] = $result->isPositive() ? EntryLineDraft::credit(self::PROFIT_ACCOUNT, $result, $label) : EntryLineDraft::debit(self::LOSS_ACCOUNT, $result->negated(), $label);
        }

        return new OpeningComputation($out, $result, $leftOut);
    }

    private static function key(ClosingLine $line): string
    {
        return $line->account.'|'.$line->thirdParty;
    }

    /** « F0042 · Facture Rivoire » - the pièce kept in the label, the entry's being « À-nouveaux ». */
    private static function label(ClosingLine $line): string
    {
        $label = '' === $line->document ? $line->label : $line->document.' · '.$line->label;

        return mb_strimwidth($label, 0, EntryRules::LABEL_MAX, '…');
    }
}
