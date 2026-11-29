<?php

declare(strict_types=1);

namespace App\Service\Tax\Liasse;

/**
 * What feeds the annexed tables of the tax return (step 3.7c; `annex` of fixtures/accounting/liasse/<chart>.yaml),
 * pure: the 2054 and 2055 from the register of fixed assets by the asset's account (`register`: gross
 * start, increase, decrease; depreciation likewise), the 2056, the 2055's cadre B and the 2057's renvois
 * from the movements of the exercise (`movements`, by table: `opening`, `credit`, `debit`), the 2056's
 * « dont » from the income statement (`income`), the 2057 from the gross accounts of the balance sheet's
 * receivables and debts posts (`maturities`). Within each list an account goes to the row naming it by
 * the longest number; none when no row names it.
 *
 * @phpstan-type RegisterRow array{accounts: list<string>, gross: list<string>, depreciation: list<string>}
 * @phpstan-type MovementRow array{accounts: list<string>, opening: ?string, credit: ?string, debit: ?string}
 * @phpstan-type IncomeRow array{case: string, accounts: list<string>}
 * @phpstan-type MaturityLine array{case: string, accounts: list<string>, short: ?string, long: ?string}
 * @phpstan-type MaturitySide array{posts: list<string>, short: string, long: ?string, lines: list<MaturityLine>}
 */
final readonly class LiasseAnnexMapping
{
    public const array MOVEMENT_TABLES = ['provisions', 'derogatory', 'loans'];
    public const array SIDES = ['receivables', 'debts'];

    /**
     * @param list<RegisterRow>                 $register
     * @param array<string, list<MovementRow>>  $movements table (MOVEMENT_TABLES) => rows
     * @param list<IncomeRow>                   $income
     * @param array<string, MaturitySide>       $maturities side (SIDES) => its posts, totals and lines
     */
    public function __construct(
        public bool $verified,
        public ?string $note,
        public array $register,
        public array $movements,
        public array $income,
        public array $maturities,
    ) {
    }

    /** @return RegisterRow|null the register's row of an asset's account */
    public function registerRow(string $account): ?array
    {
        return self::longest($this->register, $account);
    }

    /** @return MovementRow|null */
    public function movementRow(string $table, string $account): ?array
    {
        return self::longest($this->movements[$table] ?? [], $account);
    }

    public function incomeCase(string $account): ?string
    {
        return self::longest($this->income, $account)['case'] ?? null;
    }

    /** @return MaturityLine|null */
    public function maturityLine(string $side, string $account): ?array
    {
        return self::longest($this->maturities[$side]['lines'] ?? [], $account);
    }

    /**
     * @template T of array{accounts: list<string>}
     *
     * @param list<T> $rows
     *
     * @return T|null
     */
    private static function longest(array $rows, string $account): ?array
    {
        $best = null;
        $length = 0;
        foreach ($rows as $row) {
            foreach ($row['accounts'] as $prefix) {
                if (str_starts_with($account, $prefix) && \strlen($prefix) > $length) {
                    $best = $row;
                    $length = \strlen($prefix);
                }
            }
        }

        return $best;
    }
}
