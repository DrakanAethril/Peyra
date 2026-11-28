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

    /** @return array{forecast: ?ForecastResult, forecastRefusal: ?string, plan: ?BudgetResult, planRefusal: ?string} */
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

        return ['forecast' => $forecast, 'forecastRefusal' => $forecastRefusal, 'plan' => $plan, 'planRefusal' => $planRefusal];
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
