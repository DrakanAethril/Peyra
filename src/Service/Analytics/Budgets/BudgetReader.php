<?php

declare(strict_types=1);

namespace App\Service\Analytics\Budgets;

use App\Entity\Analytics\Budget;
use App\Enum\Analytics\ForecastBasis;
use App\Repository\Inventory\ArticleRepository;
use App\Service\Analytics\Costs\CostQuantities;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * What a budget's tables say (lot 5, step 5.3), worked out at each display from its hypotheses:
 * the forecast (SalesForecast), then the sales, production and supply (BudgetPlan), the articles
 * read from the dossier for their names and units - each with the sentence of a refusal instead.
 * A budget whose months changed reads its monthly hypotheses to the new count (zero for a month
 * added).
 */
final readonly class BudgetReader
{
    public function __construct(private ArticleRepository $articles)
    {
    }

    /**
     * @return array{forecast: ?ForecastResult, forecastRefusal: ?string, plan: ?BudgetResult, planRefusal: ?string, cash: ?CashResult, statements: ?StatementsResult, cashRefusal: ?string, sales: ?SalesVarianceResult, costs: ?CostVarianceResult, variancesRefusal: ?string}
     */
    public function calculate(Budget $budget): array
    {
        $forecast = null;
        $forecastRefusal = null;
        $settings = $budget->getForecast();
        if ([] !== $settings['observations']) {
            try {
                $forecast = SalesForecast::compute(new ForecastInput(
                    $settings['firstYear'],
                    $settings['seasons'],
                    ForecastBasis::tryFrom($settings['basis']) ?? ForecastBasis::Trend,
                    array_map(static fn (string $value): BigDecimal => BigDecimal::of($value), $settings['observations']),
                    $settings['horizon'],
                ));
            } catch (BudgetRefused $refused) {
                $forecastRefusal = $refused->getMessage();
            }
        }
        try {
            $plan = BudgetPlan::compute($this->read($budget));
            $planRefusal = null;
        } catch (BudgetRefused $refused) {
            $plan = null;
            $planRefusal = $refused->getMessage();
        }

        $cash = null;
        $statements = null;
        $cashRefusal = null;
        $finance = $budget->getFinance();
        if (null !== $plan && 3 === \count($finance['collection'])) {
            try {
                $cash = CashBudget::compute($this->cashInput($budget, $plan));
                $unitCosts = [];
                foreach ($finance['unitCosts'] as $row) {
                    $unitCosts[$row['article']] = Money::cents($row['cost']);
                }
                $statements = ForecastStatements::compute($cash, $plan, $unitCosts, BigDecimal::of('' === $finance['taxRate'] ? '0' : $finance['taxRate']));
            } catch (BudgetRefused $refused) {
                $cashRefusal = $refused->getMessage();
            }
        }
        $sales = null;
        $costs = null;
        $variancesRefusal = null;
        $variances = $budget->getVariances();
        if (null !== $plan && $variances['months'] > 0) {
            try {
                $sales = SalesVariances::compute(self::salesVarianceProducts($budget, $plan));
                if ([] !== $variances['elements']) {
                    $costs = CostVariances::compute(BigDecimal::of($variances['production']), array_map(static fn (array $e): CostElement => new CostElement(
                        $e['label'],
                        'centre' === $e['kind'],
                        BigDecimal::of($e['stdQuantity']),
                        Money::cents($e['stdPrice']),
                        BigDecimal::of($e['actualQuantity']),
                        Money::cents($e['actualCost']),
                        Money::cents($e['fixed']),
                        BigDecimal::of($e['normal']),
                    ), $variances['elements']));
                }
            } catch (BudgetRefused $refused) {
                $variancesRefusal = $refused->getMessage();
            }
        }

        return ['forecast' => $forecast, 'forecastRefusal' => $forecastRefusal, 'plan' => $plan, 'planRefusal' => $planRefusal, 'cash' => $cash, 'statements' => $statements, 'cashRefusal' => $cashRefusal, 'sales' => $sales, 'costs' => $costs, 'variancesRefusal' => $variancesRefusal];
    }

    /** The cash budget's input: the plan's sales and purchases, the budget's finance hypotheses. */
    private function cashInput(Budget $budget, BudgetResult $plan): CashInput
    {
        $finance = $budget->getFinance();
        $decimals = static fn (array $values): array => array_values(array_map(static fn (string $value): BigDecimal => BigDecimal::of('' === $value ? '0' : $value), $values));
        $opening = [];
        foreach (OpeningBalance::FIELDS as $field) {
            $opening[] = Money::cents($finance['opening'][$field] ?? 0);
        }
        $lines = [];
        foreach ($finance['lines'] as $line => $amounts) {
            $lines[$line] = array_map(static fn (int $cents): Money => Money::cents($cents), $amounts);
        }
        $investments = [];
        $first = $budget->getFirstMonth();
        foreach ($finance['investments'] as $row) {
            $date = new \DateTimeImmutable($row['date']);
            $month = ((int) $date->format('Y') - (int) $first->format('Y')) * 12 + (int) $date->format('n') - (int) $first->format('n');
            $investments[] = new Investment($row['label'], $month, Money::cents($row['amount']), $row['years']);
        }

        return new CashInput(
            $plan->months,
            $plan->salesByMonth(),
            $plan->purchasesByMonth(),
            BigDecimal::of('' === $finance['vatRate'] ? '0' : $finance['vatRate']),
            $decimals($finance['collection']),
            $decimals($finance['payment']),
            new OpeningBalance(...$opening),
            $lines,
            $investments,
        );
    }

    /**
     * Each product of the budget against what it actually sold over the months analysed: the
     * budget's quantity of those months at its price, the standard unit cost of the statements step.
     *
     * @return list<SalesVarianceProduct>
     */
    private static function salesVarianceProducts(Budget $budget, BudgetResult $plan): array
    {
        $variances = $budget->getVariances();
        $costs = [];
        foreach ($budget->getFinance()['unitCosts'] as $row) {
            $costs[$row['article']] = Money::cents($row['cost']);
        }
        $actuals = [];
        foreach ($variances['actuals'] as $row) {
            $actuals[$row['article']] = $row;
        }
        $products = [];
        foreach ($plan->products as $productPlan) {
            $product = $productPlan->product;
            $actual = $actuals[$product->code] ?? null;
            $products[] = new SalesVarianceProduct(
                $product->code,
                $product->label,
                BigDecimal::sum(BigDecimal::zero(), ...\array_slice($product->sales, 0, $variances['months'])),
                $product->price,
                BigDecimal::of($actual['quantity'] ?? '0'),
                Money::cents($actual['revenue'] ?? 0),
                $costs[$product->code] ?? Money::zero(),
            );
        }

        return $products;
    }

    public function read(Budget $budget): BudgetInput
    {
        $dossier = $budget->getDossier();
        $months = $budget->getMonths();
        $labels = [];
        $units = [];
        $name = function (string $code) use ($dossier, &$labels, &$units): string {
            if (!isset($labels['#'.$code])) {
                $article = $this->articles->findOneByCode($dossier, $code) ?? throw new BudgetRefused(\sprintf('L’article %s n’est plus dans le dossier.', $code));
                $labels['#'.$code] = $article->getDesignation();
                $units['#'.$code] = $article->getUnit();
            }

            return $labels['#'.$code];
        };
        $monthly = static function (array $values) use ($months): array {
            $list = [];
            for ($m = 0; $m < $months; ++$m) {
                $value = $values[$m] ?? '0';
                $list[] = BigDecimal::of(\is_string($value) ? $value : '0');
            }

            return $list;
        };

        $products = [];
        $materialLabels = [];
        foreach ($budget->getProducts() as $row) {
            $label = $name($row['article']);
            $materials = [];
            foreach (CostQuantities::parse($row['materials'])['values'] as $component) {
                $materialLabels[$component['code']] = $name($component['code']);
                $materials[] = $component;
            }
            $products[] = new BudgetProduct($row['article'], $label, $units['#'.$row['article']] ?? '', Money::cents($row['price']), BigDecimal::of($row['initial']), $monthly($row['sales']), $monthly($row['finals']), $materials);
        }
        $supplies = [];
        foreach ($budget->getMaterials() as $row) {
            $label = $name($row['article']);
            $materialLabels[$row['article']] = $label;
            $supplies[] = new BudgetMaterial(
                $row['article'],
                $label,
                $units['#'.$row['article']] ?? '',
                Money::cents($row['price']),
                BigDecimal::of($row['initial']),
                BigDecimal::of($row['safety']),
                $row['delay'],
                Money::cents($row['orderCost']),
                BigDecimal::of($row['rate']),
                '' === $row['quantity'] ? null : BigDecimal::of($row['quantity']),
            );
        }

        return new BudgetInput($budget->getFirstMonth(), $months, $products, $supplies, $materialLabels);
    }
}
