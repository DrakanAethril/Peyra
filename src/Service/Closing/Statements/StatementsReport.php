<?php

declare(strict_types=1);

namespace App\Service\Closing\Statements;

use App\Service\Shared\Money;

/**
 * The financial statements of an exercise as FinancialStatements computes them from its trial balance:
 * the balance sheet (assets, liabilities), the income statement and its results, the net turnover,
 * the intermediate management balances, and the accounts no post takes (an anomaly: the balance sheet
 * then shows a gap equal to their balance). `previous` figures are null without a previous exercise.
 */
final readonly class StatementsReport
{
    /**
     * @param list<RubricAmounts>       $assets
     * @param list<RubricAmounts>       $liabilities
     * @param list<RubricAmounts>       $income
     * @param list<FigurePair>          $results
     * @param list<IntermediateAmounts> $intermediate
     * @param list<AccountAmount>       $unclassified
     */
    public function __construct(
        public StatementLayout $layout,
        public array $assets,
        public array $liabilities,
        public array $income,
        public array $results,
        public FigurePair $turnover,
        public array $intermediate,
        public array $unclassified,
        public bool $hasPrevious,
    ) {
    }

    /** The assets' totals: gross, depreciation, net and the previous net. */
    public function assetsTotal(): RubricAmounts
    {
        return self::sum(new StatementRubric('T', null, $this->layout->assetsTotal), $this->assets, $this->hasPrevious);
    }

    public function liabilitiesTotal(): RubricAmounts
    {
        return self::sum(new StatementRubric('T', null, $this->layout->liabilitiesTotal), $this->liabilities, $this->hasPrevious);
    }

    /** The result of the exercise: the income statement's last line, the one the balance sheet carries. */
    public function netResult(): FigurePair
    {
        foreach ($this->layout->results as $i => $result) {
            if ($result->net) {
                return $this->results[$i];
            }
        }

        throw new \LogicException('A layout has its net result.');
    }

    /** Total assets minus total liabilities: zero when every account with a balance has its post. */
    public function gap(): Money
    {
        return $this->assetsTotal()->net()->minus($this->liabilitiesTotal()->gross);
    }

    public function isBalanced(): bool
    {
        return $this->gap()->isZero();
    }

    /** @return list<FigurePair> the results drawn after a rubric of the income statement */
    public function resultsAfter(string $rubric): array
    {
        $after = [];
        foreach ($this->layout->results as $i => $result) {
            if ($result->after === $rubric) {
                $after[] = $this->results[$i];
            }
        }

        return $after;
    }

    public function post(string $code): ?PostAmounts
    {
        foreach ([...$this->assets, ...$this->liabilities, ...$this->income] as $rubric) {
            foreach ($rubric->posts as $post) {
                if ($post->post->code === $code) {
                    return $post;
                }
            }
        }

        return null;
    }

    /** @param list<RubricAmounts> $rubrics */
    private static function sum(StatementRubric $rubric, array $rubrics, bool $hasPrevious): RubricAmounts
    {
        return new RubricAmounts(
            $rubric,
            [],
            Money::sum(array_map(static fn (RubricAmounts $one): Money => $one->gross, $rubrics)),
            Money::sum(array_map(static fn (RubricAmounts $one): Money => $one->depreciation, $rubrics)),
            $hasPrevious ? Money::sum(array_map(static fn (RubricAmounts $one): Money => $one->previous ?? Money::zero(), $rubrics)) : null,
        );
    }
}
