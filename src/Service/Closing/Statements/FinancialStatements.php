<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * The financial statements as a pure function (step 3.6): a trial balance in, the posts out. Each
 * account goes to the post the layout gives it (StatementLayout::place()), in the post's natural sign;
 * the balance sheet's result post receives the income statement's result as long as the classes 6 and
 * 7 are not closed into it, so the balance sheet balances whenever every account with a balance has its
 * post (the gap is otherwise the balance of the accounts left out). The intermediate management
 * balances read the lines of the income statement, so their last one is its result.
 */
final class FinancialStatements
{
    public const string RESULT_LABEL = 'Résultat de l’exercice (compte de résultat)';

    /**
     * @param list<AccountAmount>      $current  the exercise's trial balance
     * @param list<AccountAmount>|null $previous the previous exercise's, null when there is none to compare
     */
    public static function compute(StatementLayout $layout, array $current, ?array $previous = null): StatementsReport
    {
        $now = self::period($layout, $current);
        $before = null === $previous ? null : self::period($layout, $previous);

        $rubricsOf = static function (array $rubrics, array $posts) use ($now, $before): array {
            $blocks = [];
            foreach ($rubrics as $rubric) {
                $lines = [];
                foreach ($posts as $post) {
                    if ($post->rubric === $rubric->code) {
                        $lines[] = self::post($post, $now, $before);
                    }
                }
                $blocks[] = new RubricAmounts(
                    $rubric,
                    $lines,
                    Money::sum(array_map(static fn (PostAmounts $line): Money => $line->gross, $lines)),
                    Money::sum(array_map(static fn (PostAmounts $line): Money => $line->depreciation, $lines)),
                    null === $before ? null : Money::sum(array_map(static fn (PostAmounts $line): Money => $line->previous ?? Money::zero(), $lines)),
                );
            }

            return $blocks;
        };

        $results = [];
        foreach ($layout->results as $result) {
            $results[] = new FigurePair($result->code, $result->label, self::result($result, $now['rubrics']), null === $before ? null : self::result($result, $before['rubrics']));
        }

        $intermediate = [];
        $balancesNow = [];
        $balancesBefore = [];
        foreach ($layout->intermediate as $balance) {
            $terms = [];
            foreach ($balance->terms as $term) {
                $terms[] = new FigurePair('', $term->label, self::term($term, $now, $balancesNow), null === $before ? null : self::term($term, $before, $balancesBefore));
            }
            $balancesNow[$balance->code] = Money::sum(array_map(static fn (FigurePair $term): Money => $term->amount, $terms));
            $balancesBefore[$balance->code] = Money::sum(array_map(static fn (FigurePair $term): Money => $term->previous ?? Money::zero(), $terms));
            $intermediate[] = new IntermediateAmounts(new FigurePair($balance->code, $balance->label, $balancesNow[$balance->code], null === $before ? null : $balancesBefore[$balance->code]), $terms, $balance->memo);
        }

        $turnover = static fn (array $period): Money => Money::sum(array_map(static fn (string $line): Money => $period['posts'][$line]['gross'] ?? Money::zero(), $layout->turnover['lines']));

        return new StatementsReport(
            $layout,
            $rubricsOf($layout->assetRubrics, $layout->assetPosts),
            $rubricsOf($layout->liabilityRubrics, $layout->liabilityPosts),
            $rubricsOf($layout->incomeRubrics, $layout->incomeLines),
            $results,
            new FigurePair('CA', $layout->turnover['label'], $turnover($now), null === $before ? null : $turnover($before)),
            $intermediate,
            $now['unclassified'],
            null !== $before,
        );
    }

    /**
     * The annexe's table of provisions and impairments: per group of accounts that moved, the opening
     * (the à-nouveaux), the increases (the credits of the exercise), the decreases (its debits) and the
     * closing, all as credit balances; then the total.
     *
     * @param list<AccountMovement> $movements
     *
     * @return list<TableRow> the groups, the total last; empty when nothing moved
     */
    public static function provisions(StatementLayout $layout, array $movements): array
    {
        $rows = [];
        foreach ($layout->provisions as $group) {
            $opening = $increases = $decreases = Money::zero();
            $found = false;
            foreach ($movements as $movement) {
                foreach ($group['accounts'] as $prefix) {
                    if (str_starts_with($movement->number, $prefix)) {
                        $opening = $opening->minus($movement->opening);
                        $increases = $increases->plus($movement->credit);
                        $decreases = $decreases->plus($movement->debit);
                        $found = true;
                        break;
                    }
                }
            }
            if ($found && !($opening->isZero() && $increases->isZero() && $decreases->isZero())) {
                $rows[] = new TableRow($group['label'], [$opening, $increases, $decreases, $opening->plus($increases)->minus($decreases)]);
            }
        }

        return [] === $rows ? [] : [...$rows, TableRow::total('Total', $rows, 4)];
    }

    /**
     * The annexe's state of receivables (`debts` false) or of debts by term: per post of the layout's
     * list that holds something, its gross amount, the part at one year at most and the part at more
     * than one year (the accounts the layout reads as long-term, less what `dueWithinYear` says of a
     * loan account: the capital falling due in the next twelve months, from the loans' tables of the
     * inventory work, step 3.5); then the total.
     *
     * @param array<array-key, Money> $dueWithinYear by account number
     *
     * @return list<TableRow> the posts, the total last; empty when none holds anything
     */
    public static function maturities(StatementsReport $report, bool $debts, array $dueWithinYear = []): array
    {
        $layout = $report->layout;
        $rows = [];
        foreach ($debts ? $layout->debts : $layout->receivables as $code) {
            $post = $report->post($code);
            if (null === $post) {
                continue;
            }
            $short = $long = Money::zero();
            foreach ($post->accounts as $account) {
                if ($account->depreciation) {
                    continue;
                }
                if (!self::isLongTerm($account->number, $layout->longTerm)) {
                    $short = $short->plus($account->amount);
                    continue;
                }
                $within = $dueWithinYear[$account->number] ?? Money::zero();
                $within = $within->compareTo($account->amount) > 0 ? $account->amount : $within;
                $within = $within->isNegative() ? Money::zero() : $within;
                $short = $short->plus($within);
                $long = $long->plus($account->amount->minus($within));
            }
            if (!$short->isZero() || !$long->isZero()) {
                $rows[] = new TableRow($post->post->label, [$short->plus($long), $short, $long]);
            }
        }

        return [] === $rows ? [] : [...$rows, TableRow::total('Total', $rows, 3)];
    }

    /**
     * Whether an account of the receivables and debts is read at more than one year: its number starts with one of
     * the layout's `long_term`, but accrued interest (1688, 1788, 2688, 2768), which falls due within the year
     * (review 3.9: the loans' accrued interest was classed beyond one year).
     *
     * @param list<string> $longTerm
     */
    public static function isLongTerm(string $number, array $longTerm): bool
    {
        foreach (['1688', '1788', '2688', '2768'] as $accrued) {
            if (str_starts_with($number, $accrued)) {
                return false;
            }
        }

        return [] !== array_filter($longTerm, static fn (string $prefix): bool => str_starts_with($number, $prefix));
    }

    /** An account's amount in its natural sign on the income statement: a charge debit - credit, a product credit - debit. */
    public static function natural(string $number, Money $balance): Money
    {
        return str_starts_with($number, '7') ? $balance->negated() : $balance;
    }

    /**
     * One exercise placed: per post, its gross amount, its depreciation and its accounts; per rubric
     * of the income statement, its total; the accounts left out.
     *
     * @param list<AccountAmount> $amounts
     *
     * @return array{posts: array<string, array{gross: Money, depreciation: Money, accounts: list<array{number: string, label: string, depreciation: bool, amount: Money}>}>, rubrics: array<string, Money>, accounts: list<AccountAmount>, unclassified: list<AccountAmount>}
     */
    private static function period(StatementLayout $layout, array $amounts): array
    {
        $posts = [];
        $unclassified = [];
        foreach ($amounts as $account) {
            if ($account->balance->isZero()) {
                continue;
            }
            $rule = $layout->place($account->number, $account->balance);
            if (null === $rule) {
                $unclassified[] = $account;
                continue;
            }
            $amount = $rule->amountOf($account->number, $account->balance);
            $posts[$rule->post] ??= ['gross' => Money::zero(), 'depreciation' => Money::zero(), 'accounts' => []];
            $posts[$rule->post][$rule->depreciation ? 'depreciation' : 'gross'] = $posts[$rule->post][$rule->depreciation ? 'depreciation' : 'gross']->plus($amount);
            $posts[$rule->post]['accounts'][] = ['number' => $account->number, 'label' => $account->label, 'depreciation' => $rule->depreciation, 'amount' => $amount];
        }

        $rubrics = [];
        foreach ($layout->incomeLines as $line) {
            $rubrics[$line->rubric] = ($rubrics[$line->rubric] ?? Money::zero())->plus($posts[$line->code]['gross'] ?? Money::zero());
        }
        foreach ($layout->results as $result) {
            if ($result->net) {
                $net = self::result($result, $rubrics);
                foreach ($layout->liabilityPosts as $post) {
                    if ($post->result && !$net->isZero()) {
                        $posts[$post->code] ??= ['gross' => Money::zero(), 'depreciation' => Money::zero(), 'accounts' => []];
                        $posts[$post->code]['gross'] = $posts[$post->code]['gross']->plus($net);
                        $posts[$post->code]['accounts'][] = ['number' => '', 'label' => self::RESULT_LABEL, 'depreciation' => false, 'amount' => $net];
                    }
                }
            }
        }

        return ['posts' => $posts, 'rubrics' => $rubrics, 'accounts' => $amounts, 'unclassified' => $unclassified];
    }

    /**
     * @param array{posts: array<string, array{gross: Money, depreciation: Money, accounts: list<array{number: string, label: string, depreciation: bool, amount: Money}>}>, rubrics: array<string, Money>, accounts: list<AccountAmount>, unclassified: list<AccountAmount>}       $now
     * @param array{posts: array<string, array{gross: Money, depreciation: Money, accounts: list<array{number: string, label: string, depreciation: bool, amount: Money}>}>, rubrics: array<string, Money>, accounts: list<AccountAmount>, unclassified: list<AccountAmount>}|null  $before
     */
    private static function post(StatementPost $post, array $now, ?array $before): PostAmounts
    {
        $here = $now['posts'][$post->code] ?? null;
        $there = null === $before ? null : ($before['posts'][$post->code] ?? null);
        $accounts = [];
        foreach ($here['accounts'] ?? [] as $account) {
            $key = $account['number'].'|'.($account['depreciation'] ? 'd' : 'g').'|'.$account['label'];
            $accounts[$key] = ['number' => $account['number'], 'label' => $account['label'], 'depreciation' => $account['depreciation'], 'amount' => $account['amount'], 'previous' => null === $before ? null : Money::zero()];
        }
        foreach ($there['accounts'] ?? [] as $account) {
            $key = $account['number'].'|'.($account['depreciation'] ? 'd' : 'g').'|'.$account['label'];
            $accounts[$key] ??= ['number' => $account['number'], 'label' => $account['label'], 'depreciation' => $account['depreciation'], 'amount' => Money::zero(), 'previous' => Money::zero()];
            $accounts[$key]['previous'] = $account['amount'];
        }
        $lines = array_map(static fn (array $account): PostAccount => new PostAccount($account['number'], $account['label'], $account['depreciation'], $account['amount'], $account['previous']), array_values($accounts));
        usort($lines, static fn (PostAccount $a, PostAccount $b): int => [$a->depreciation, '' === $a->number, $a->number] <=> [$b->depreciation, '' === $b->number, $b->number]);

        return new PostAmounts(
            $post,
            $here['gross'] ?? Money::zero(),
            $here['depreciation'] ?? Money::zero(),
            null === $before ? null : ($there['gross'] ?? Money::zero())->minus($there['depreciation'] ?? Money::zero()),
            $lines,
        );
    }

    /** @param array<string, Money> $rubrics */
    private static function result(StatementResult $result, array $rubrics): Money
    {
        $amount = Money::zero();
        foreach ($result->sum as $term) {
            $value = $rubrics[ltrim($term, '-')] ?? Money::zero();
            $amount = str_starts_with($term, '-') ? $amount->minus($value) : $amount->plus($value);
        }

        return $amount;
    }

    /**
     * A term of an intermediate balance, signed as it counts.
     *
     * @param array{posts: array<string, array{gross: Money, depreciation: Money, accounts: list<array{number: string, label: string, depreciation: bool, amount: Money}>}>, rubrics: array<string, Money>, accounts: list<AccountAmount>, unclassified: list<AccountAmount>} $period
     * @param array<string, Money> $balances the balances already computed
     */
    private static function term(IntermediateTerm $term, array $period, array $balances): Money
    {
        $amount = null === $term->balance ? Money::zero() : ($balances[$term->balance] ?? Money::zero());
        foreach ($term->lines as $line) {
            $amount = $amount->plus($period['posts'][$line]['gross'] ?? Money::zero());
        }
        if ([] !== $term->accounts) {
            foreach ($period['accounts'] as $account) {
                if ($term->names($account->number)) {
                    $amount = $amount->plus(self::natural($account->number, $account->balance));
                }
            }
        }

        return $term->sign < 0 ? $amount->negated() : $amount;
    }
}
