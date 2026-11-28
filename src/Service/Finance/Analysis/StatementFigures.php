<?php

declare(strict_types=1);

namespace App\Service\Finance\Analysis;

use App\Service\Closing\Statements\PostAmounts;
use App\Service\Closing\Statements\RubricAmounts;
use App\Service\Closing\Statements\StatementsReport;
use App\Service\Shared\Money;

/**
 * One exercise of the financial statements (step 3.6) as the financial analysis reads it: the accounts
 * of each post of the balance sheet (in the post's sign, the depreciation apart), the accounts of the
 * income statement in their natural sign, the intermediate management balances by code - the
 * exercise's, or the previous one's (`previous`). Nothing is read from the books a second time.
 */
final readonly class StatementFigures
{
    /**
     * @param array<string, list<array{number: string, depreciation: bool, amount: Money}>> $balancePosts by post code, assets and liabilities
     * @param array<string, string>                                                        $labels       of the posts, by code
     * @param array<string, Money>                                                         $incomePosts  the lines of the income statement, by code
     * @param list<array{number: string, amount: Money}>                                   $incomeAccounts
     * @param array<string, Money>                                                         $balances     the intermediate balances, by code
     * @param array<string, array{label: string, formula: string, memo: bool}>               $balanceRows  their label and how each is made, by code, in order
     * @param list<string>                                                                 $assetPosts   the codes of the asset posts
     * @param Money                                                                        $gap          total assets less total liabilities (an account with no post)
     */
    public function __construct(
        public array $balancePosts,
        public array $labels,
        public array $incomePosts,
        public array $incomeAccounts,
        public array $balances,
        public array $balanceRows,
        public array $assetPosts,
        public Money $gap,
    ) {
    }

    public static function of(StatementsReport $report, bool $previous = false): self
    {
        $balancePosts = $labels = $incomePosts = $incomeAccounts = $balances = $balanceRows = $assetPosts = [];
        $amount = static fn (?Money $now, ?Money $before): Money => ($previous ? $before : $now) ?? Money::zero();
        foreach ([...$report->assets, ...$report->liabilities] as $i => $rubric) {
            foreach (self::posts($rubric) as $post) {
                $code = $post->post->code;
                $labels[$code] = $post->post->label;
                if ($i < \count($report->assets)) {
                    $assetPosts[] = $code;
                }
                foreach ($post->accounts as $account) {
                    $value = $amount($account->amount, $account->previous);
                    if (!$value->isZero()) {
                        $balancePosts[$code][] = ['number' => $account->number, 'depreciation' => $account->depreciation, 'amount' => $value];
                    }
                }
            }
        }
        foreach ($report->income as $rubric) {
            foreach (self::posts($rubric) as $post) {
                $labels[$post->post->code] = $post->post->label;
                $total = Money::zero();
                foreach ($post->accounts as $account) {
                    $value = $amount($account->amount, $account->previous);
                    $total = $total->plus($value);
                    if (!$value->isZero()) {
                        $incomeAccounts[] = ['number' => $account->number, 'amount' => $value];
                    }
                }
                $incomePosts[$post->post->code] = $total;
            }
        }
        foreach ($report->intermediate as $balance) {
            $balances[$balance->balance->code] = $amount($balance->balance->amount, $balance->balance->previous);
        }
        foreach ($report->layout->intermediate as $balance) {
            $formula = '';
            foreach ($balance->terms as $i => $term) {
                $formula .= ($term->sign < 0 ? ' − ' : (0 === $i ? '' : ' + ')).$term->label;
            }
            $balanceRows[$balance->code] = ['label' => $balance->label, 'formula' => $formula, 'memo' => $balance->memo];
        }
        $gap = $previous
            ? ($report->assetsTotal()->previous ?? Money::zero())->minus($report->liabilitiesTotal()->previous ?? Money::zero())
            : $report->gap();

        return new self($balancePosts, $labels, $incomePosts, $incomeAccounts, $balances, $balanceRows, $assetPosts, $gap);
    }

    /** An intermediate management balance (step 3.6): « VAJ », « EBE », « REX », « RCAI », « RN »… */
    public function balance(string $code): Money
    {
        return $this->balances[$code] ?? Money::zero();
    }

    /** The gross amount of balance sheet posts (their accounts in the post's sign, depreciation left out). */
    public function gross(string ...$codes): Money
    {
        $total = Money::zero();
        foreach ($codes as $code) {
            foreach ($this->balancePosts[$code] ?? [] as $account) {
                if (!$account['depreciation']) {
                    $total = $total->plus($account['amount']);
                }
            }
        }

        return $total;
    }

    /** The depreciation and impairment of every asset post. */
    public function depreciation(): Money
    {
        $total = Money::zero();
        foreach ($this->balancePosts as $accounts) {
            foreach ($accounts as $account) {
                if ($account['depreciation']) {
                    $total = $total->plus($account['amount']);
                }
            }
        }

        return $total;
    }

    /** The sum of lines of the income statement, each in its natural sign. */
    public function lines(string ...$codes): Money
    {
        return Money::sum(array_map(fn (string $code): Money => $this->incomePosts[$code] ?? Money::zero(), $codes));
    }

    /**
     * The accounts of the income statement whose number starts with one of `prefixes` and none of
     * `except`, in their natural sign (a charge debit - credit, a product credit - debit).
     *
     * @param list<string> $prefixes
     * @param list<string> $except
     */
    public function accounts(array $prefixes, array $except = []): Money
    {
        $total = Money::zero();
        foreach ($this->incomeAccounts as $account) {
            if (self::starts($account['number'], $prefixes) && !self::starts($account['number'], $except)) {
                $total = $total->plus($account['amount']);
            }
        }

        return $total;
    }

    /** @param list<string> $prefixes */
    public static function starts(string $number, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($number, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<PostAmounts> */
    private static function posts(RubricAmounts $rubric): array
    {
        return $rubric->posts;
    }
}
