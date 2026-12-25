<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Enum\Accounting\AccountNature;
use App\Service\Shared\Money;

/**
 * Where the actual of a line of the forecast income statement is read in the general accounting
 * (lot 5, step 5.3), by the PCG's account numbers - a pure function: sales on 70, purchases of
 * materials on 601, 602 and their rebates 6091, 6092, the change in stocks on 603 and 713,
 * external charges on 604 to 608, their rebates, 61, 62 and the royalties of 651 (a software paid by
 * subscription is a running cost the budgets hold there; the losses and shares of 654 to 658 are not),
 * personnel on 64 with the taxes on the payroll, 631 and 633, depreciation on 681, interest on 66; cash on the bank and cash accounts. A charge is read as its debit balance, a
 * product as its credit balance.
 */
final class BudgetAccounts
{
    public const array PREFIXES = [
        'sales' => ['70'],
        'purchases' => ['601', '602', '6091', '6092'],
        'stocks' => ['603', '713'],
        'external' => ['604', '605', '606', '607', '608', '6094', '6095', '6096', '6097', '6098', '61', '62', '651'],
        'personnel' => ['631', '633', '64'],
        'depreciation' => ['681'],
        'interest' => ['66'],
    ];

    /** The income statement's line an account's balance goes to, or null. */
    public static function line(string $number): ?string
    {
        foreach (self::PREFIXES as $line => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($number, $prefix)) {
                    return $line;
                }
            }
        }

        return null;
    }

    public static function isCash(string $number): bool
    {
        return \in_array(AccountNature::of($number), [AccountNature::Bank, AccountNature::Cash], true);
    }

    /**
     * The actual of each line from the balances (debit − credit) of the accounts that moved.
     *
     * @param array<string, Money> $balances by account number, each prefixed with « # »
     *
     * @return array<string, Money> by line
     */
    public static function lines(array $balances): array
    {
        $lines = array_fill_keys(array_keys(self::PREFIXES), Money::zero());
        foreach ($balances as $key => $balance) {
            $line = self::line(substr($key, 1));
            if (null !== $line) {
                $lines[$line] = $lines[$line]->plus('sales' === $line ? $balance->negated() : $balance);
            }
        }

        return $lines;
    }
}
