<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * The financial statements of one chart of accounts (step 3.6), as `fixtures/accounting/financial-statements/<chart>.yaml`
 * writes them and StatementLayouts reads them: the posts of the balance sheet and of the income
 * statement with the accounts that make them, the results, the intermediate management balances
 * and what the annexe reads. place() is the one answer to « which post does this account go to ».
 *
 * @phpstan-type Turnover array{label: string, lines: list<string>, after: string}
 * @phpstan-type Provision array{label: string, accounts: list<string>}
 */
final readonly class StatementLayout
{
    /**
     * @param list<StatementRubric>     $assetRubrics
     * @param list<StatementPost>       $assetPosts
     * @param list<StatementRubric>     $liabilityRubrics
     * @param list<StatementPost>       $liabilityPosts
     * @param list<StatementRubric>     $incomeRubrics
     * @param list<StatementPost>       $incomeLines
     * @param Turnover                  $turnover
     * @param list<StatementResult>     $results
     * @param list<IntermediateBalance> $intermediate
     * @param list<string>              $methods
     * @param list<Provision>           $provisions
     * @param list<string>              $longTerm     account numbers read at more than one year
     * @param list<string>              $receivables  posts of the state of receivables
     * @param list<string>              $debts        posts of the state of debts
     * @param list<PlacementRule>       $rules
     * @param list<string>              $outside
     */
    public function __construct(
        public string $chart,
        public string $model,
        public string $source,
        public array $assetRubrics,
        public string $assetsTotal,
        public array $assetPosts,
        public array $liabilityRubrics,
        public string $liabilitiesTotal,
        public array $liabilityPosts,
        public array $incomeRubrics,
        public array $incomeLines,
        public array $turnover,
        public array $results,
        public string $intermediateNote,
        public array $intermediate,
        public array $methods,
        public array $provisions,
        public array $longTerm,
        public array $receivables,
        public array $debts,
        private array $rules,
        private array $outside,
    ) {
    }

    /**
     * Where an account with this balance (debit minus credit) goes: the rule of the longest number
     * that names it among those whose side condition its balance meets, null when none does.
     */
    public function place(string $number, Money $balance): ?PlacementRule
    {
        $found = null;
        foreach ($this->rules as $rule) {
            if (str_starts_with($number, $rule->prefix) && $rule->accepts($balance) && \strlen($rule->prefix) > \strlen($found->prefix ?? '')) {
                $found = $rule;
            }
        }

        return $found;
    }

    /** Whether the account is one the model leaves out on purpose (accounts to clear, concessions…). */
    public function isOutside(string $number): bool
    {
        foreach ($this->outside as $prefix) {
            if (str_starts_with($number, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function post(string $code): ?StatementPost
    {
        foreach ([...$this->assetPosts, ...$this->liabilityPosts, ...$this->incomeLines] as $post) {
            if ($post->code === $code) {
                return $post;
            }
        }

        return null;
    }
}
