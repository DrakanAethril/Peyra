<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\Money;

/**
 * What the books say over a window, as the dashboard reads them (step 5.7): each account's movements
 * of the window (debit minus credit, the window's lines only) and its balance at the window's end
 * (debit minus credit from the start of the exercise, its à-nouveaux included). Account numbers are
 * kept as strings in pairs, never as array keys (an all-digit key becomes an integer).
 */
final readonly class AccountFigures
{
    /**
     * @param list<array{0: string, 1: Money}> $movements number, debit minus credit over the window
     * @param list<array{0: string, 1: Money}> $balances  number, debit minus credit at the window's end
     */
    public function __construct(
        public array $movements,
        public array $balances,
    ) {
    }

    /**
     * Debit minus credit of the movements on the accounts starting with one of `$prefixes`, but not
     * with one of `$except`.
     *
     * @param list<string> $prefixes
     * @param list<string> $except
     */
    public function moved(array $prefixes, array $except = []): Money
    {
        return self::sum($this->movements, $prefixes, $except);
    }

    /**
     * @param list<string> $prefixes
     * @param list<string> $except
     */
    public function balance(array $prefixes, array $except = []): Money
    {
        return self::sum($this->balances, $prefixes, $except);
    }

    /**
     * @param list<array{0: string, 1: Money}> $pairs
     * @param list<string>                     $prefixes
     * @param list<string>                     $except
     */
    private static function sum(array $pairs, array $prefixes, array $except): Money
    {
        $total = Money::zero();
        foreach ($pairs as [$number, $amount]) {
            if (self::startsWithAny($number, $prefixes) && !self::startsWithAny($number, $except)) {
                $total = $total->plus($amount);
            }
        }

        return $total;
    }

    /** @param list<string> $prefixes */
    private static function startsWithAny(string $number, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($number, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
