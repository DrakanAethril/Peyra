<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Closing\Inventory\EntryLines;
use App\Service\Closing\Inventory\InventoryComputation;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryField;
use App\Service\Closing\Inventory\InventoryFieldType;
use App\Service\Closing\Inventory\InventoryTable;
use App\Service\Closing\Inventory\LineValue;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * Stocks (step 3.5), pure, by the method of the « inventaire intermittent »: each stock account (31 to
 * 35, 37) cancels its initial stock - what it opened the exercise on, or its last count when the year already counted it
 * (step 9D.A) - against its variation account (6031, 6032, 6037; 7133, 7134, 7135) and records the final stock typed; every stock
 * account that holds a balance takes part, at a nil final stock unless a line gives one. The depreciation is
 * renewed: what each depreciation account (39 + the stock's number) opened on is written back (7817),
 * the depreciation typed at the last day is charged (6817).
 */
final class StocksAssistant implements InventoryAssistant
{
    private const array VARIATION = ['1' => '603100', '2' => '603200', '3' => '713300', '4' => '713400', '5' => '713500', '7' => '603700'];

    /** The impairment account of a stock account: 39 and the stock account's second digit on (391000 for 310000). */
    public static function depreciationAccountOf(string $account): string
    {
        return substr('39'.substr($account, 1), 0, \strlen($account));
    }

    public const string DOTATION = '681730';
    public const string REPRISE = '781730';

    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Stocks;
    }

    public function explanation(): string
    {
        return 'Une ligne par compte de stock : le stock final et la dépréciation au dernier jour de l’exercice, tels que l’inventaire les donne. Le stock initial est lu dans les à-nouveaux, ou dans le dernier comptage passé dans l’exercice ; un compte de stock ouvert sur un solde et absent des lignes est soldé. La dépréciation antérieure est reprise en entier, la nouvelle est dotée.';
    }

    public function fields(InventoryContext $context): array
    {
        return [
            new InventoryField('account', 'Compte de stock', InventoryFieldType::Account, true),
            new InventoryField('final', 'Stock final', InventoryFieldType::Amount),
            new InventoryField('impairment', 'Dépréciation', InventoryFieldType::Amount),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        $seen = [];
        foreach ($lines as $index => $line) {
            $account = LineValue::text($line, 'account');
            if ('' !== $account && null === self::variation($account)) {
                $errors[$index]['account'] = 'Un compte de stock (31 à 35, 37) est attendu.';
            } elseif (isset($seen[$account])) {
                $errors[$index]['account'] = 'Ce compte a déjà sa ligne.';
            }
            $seen[$account] = true;
            if (LineValue::int($line, 'final') < 0 || LineValue::int($line, 'impairment') < 0) {
                $errors[$index]['final'] = 'Un stock et sa dépréciation sont positifs.';
            }
        }

        return $errors;
    }

    /**
     * The lines a form starts with: one per stock account that opened on a balance, at a nil final stock.
     *
     * @return list<array<string, string|int|bool>>
     */
    public static function startingLines(InventoryContext $context): array
    {
        $lines = [];
        foreach (self::openedAccounts($context) as $account) {
            $lines[] = ['account' => $account, 'final' => 0, 'impairment' => 0];
        }

        return $lines;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        /** @var array<string, array{final: Money, impairment: Money}> $byAccount */
        $byAccount = [];
        foreach ($lines as $line) {
            $byAccount[LineValue::text($line, 'account')] = ['final' => LineValue::money($line, 'final'), 'impairment' => LineValue::money($line, 'impairment')];
        }
        foreach (self::openedAccounts($context) as $account) {
            $byAccount[$account] ??= ['final' => Money::zero(), 'impairment' => Money::zero()];
        }
        ksort($byAccount, \SORT_STRING);

        $entry = new EntryLines();
        $rows = [];
        $counted = [];
        $totals = ['initial' => Money::zero(), 'final' => Money::zero()];
        /** @var array<string, Money> $impairments by depreciation account */
        $impairments = [];
        foreach ($byAccount as $account => $values) {
            $account = (string) $account;
            $variation = self::variation($account);
            if (null === $variation) {
                continue;
            }
            $variation = $context->account($variation);
            $initial = $context->stock($account);
            if (!$initial->equals($context->opening($account))) {
                $counted[] = \sprintf('%s : %s €', $account, FrenchFormat::amount($initial));
            }
            $entry->debit($variation, $initial)->credit($account, $initial);
            $entry->debit($account, $values['final'])->credit($variation, $values['final']);
            $depreciation = $context->account(self::depreciationAccountOf($account));
            $impairments[$depreciation] = ($impairments[$depreciation] ?? Money::zero())->plus($values['impairment']);
            $rows[] = [$account, $initial, $values['final'], $values['final']->minus($initial), $variation, null, null];
            $totals['initial'] = $totals['initial']->plus($initial);
            $totals['final'] = $totals['final']->plus($values['final']);
        }
        foreach (self::depreciationAccounts($context) as $account) {
            $impairments[$account] ??= Money::zero();
        }
        ksort($impairments, \SORT_STRING);
        $before = Money::zero();
        $after = Money::zero();
        foreach ($impairments as $account => $new) {
            $account = (string) $account;
            $previous = $context->opening($account)->negated();
            if ($previous->isZero() && $new->isZero()) {
                continue;
            }
            $entry->debit($account, $previous)->credit($context->account(self::REPRISE), $previous);
            $entry->debit($context->account(self::DOTATION), $new)->credit($account, $new);
            $rows[] = [$account, null, null, null, null, $previous, $new];
            $before = $before->plus($previous);
            $after = $after->plus($new);
        }
        $notes = null === $context->stockValue ? [] : [\sprintf('L’état du stock des articles suivis vaut %s € au %s (Achats et stocks › État du stock).', FrenchFormat::amount($context->stockValue), FrenchFormat::date($context->end))];
        if ([] !== $counted) {
            $notes[] = 'Le stock a déjà bougé dans l’exercice : la variation part du solde du compte, et non de son à-nouveau ('.implode(', ', $counted).').';
        }

        return new InventoryComputation([
            new InventoryTable('Stocks au '.FrenchFormat::date($context->end), [
                ['label' => 'Compte', 'numeric' => false],
                ['label' => 'Stock initial', 'numeric' => true],
                ['label' => 'Stock final', 'numeric' => true],
                ['label' => 'Variation (final − initial)', 'numeric' => true],
                ['label' => 'Compte de variation', 'numeric' => false],
                ['label' => 'Dépréciation antérieure', 'numeric' => true],
                ['label' => 'Dépréciation au '.FrenchFormat::date($context->end), 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', $totals['initial'], $totals['final'], $totals['final']->minus($totals['initial']), null, $before, $after]),
        ], $entry->all(), $notes);
    }

    /** The variation account of a stock account, null for an account that is not one (39, 36, 38…). */
    public static function variation(string $account): ?string
    {
        return str_starts_with($account, '3') ? (self::VARIATION[$account[1] ?? ''] ?? null) : null;
    }

    /** @return list<string> the stock accounts that opened the exercise on a balance, or hold one before the count */
    private static function openedAccounts(InventoryContext $context): array
    {
        $accounts = [];
        foreach ($context->opening + $context->stocks as $number => $_) {
            $number = (string) $number;
            if (null !== self::variation($number) && !($context->opening($number)->isZero() && $context->stock($number)->isZero())) {
                $accounts[] = $number;
            }
        }
        sort($accounts, \SORT_STRING);

        return $accounts;
    }

    /** @return list<string> the depreciation accounts of stocks that opened the exercise on a balance */
    private static function depreciationAccounts(InventoryContext $context): array
    {
        $accounts = [];
        foreach ($context->opening as $number => $balance) {
            if (str_starts_with((string) $number, '39') && !$balance->isZero()) {
                $accounts[] = (string) $number;
            }
        }

        return $accounts;
    }
}
