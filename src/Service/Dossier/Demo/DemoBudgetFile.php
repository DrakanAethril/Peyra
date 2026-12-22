<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/budgets.yaml` read and checked for its shape (lot 5, step 5.3): each budget's
 * months, its sales forecast, its products and its materials, as the rows Budgets takes (prices in
 * cents, a month's quantities as `s0`…, `f0`…), then - step 5.3b, each optional - its cash,
 * statements, variances and tracking hypotheses as the forms post them (amounts in cents, a monthly
 * line as `<line>.<month>`). What they say is Budgets' to check: a refusal fails the installation.
 *
 * @phpstan-type Steps array{cash: ?array{terms: array<string, string>, opening: array<string, string>, lines: array<string, string>, investments: list<array<string, string>>}, statements: ?array{costs: array<string, string>, taxRate: string}, variances: ?array{months: string, actuals: list<array<string, string>>, article: string, production: string, elements: list<array<string, string>>}, tracking: array<string, string>}
 */
final readonly class DemoBudgetFile
{
    /**
     * @param list<array{label: string, firstMonth: string, months: string, forecast: array{firstYear: string, seasons: string, basis: string, observations: string, horizon: string}, products: list<array<string, string>>, materials: list<array<string, string>>, steps: Steps}> $budgets
     */
    private function __construct(public array $budgets)
    {
    }

    public static function read(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path), $path);
    }

    /** The part already parsed (a file's YAML, a chunk's JSON); `$origin` names it in a fault (a file's path). */
    public static function fromArray(mixed $data, string $origin): self
    {
        if (!\is_array($data)) {
            throw new \InvalidArgumentException($origin.' : un dictionnaire est attendu.');
        }
        $budgets = [];
        foreach (self::list($data, 'budgets', '') as $index => $budget) {
            $where = 'budgets['.$index.']';
            $forecast = $budget['forecast'] ?? null;
            if (!\is_array($forecast)) {
                throw new \InvalidArgumentException($where.'.forecast : un dictionnaire est attendu.');
            }
            $products = [];
            foreach (self::list($budget, 'products', $where) as $i => $product) {
                $at = $where.'.products['.$i.']';
                $row = [
                    'article' => self::text($product, 'article', $at),
                    'price' => (string) Money::euros(self::text($product, 'price', $at))->cents,
                    'initial' => self::text($product, 'initial', $at),
                    // Left out by a service (a firm that sells hours): it uses no material.
                    'materials' => \array_key_exists('materials', $product) ? self::text($product, 'materials', $at) : '',
                ];
                foreach (['sales' => 's', 'finals' => 'f'] as $key => $prefix) {
                    foreach (preg_split('/\s+/', trim(self::text($product, $key, $at))) ?: [] as $m => $quantity) {
                        $row[$prefix.$m] = $quantity;
                    }
                }
                $products[] = $row;
            }
            $materials = [];
            foreach (self::list($budget, 'materials', $where) as $i => $material) {
                $at = $where.'.materials['.$i.']';
                $materials[] = [
                    'article' => self::text($material, 'article', $at),
                    'price' => (string) Money::euros(self::text($material, 'price', $at))->cents,
                    'initial' => self::text($material, 'initial', $at),
                    'safety' => self::text($material, 'safety', $at),
                    'delay' => self::text($material, 'delay', $at),
                    'orderCost' => (string) Money::euros(self::text($material, 'order_cost', $at))->cents,
                    'rate' => self::text($material, 'rate', $at),
                    'quantity' => \is_string($material['quantity'] ?? null) ? $material['quantity'] : '',
                ];
            }
            $budgets[] = [
                'label' => self::text($budget, 'label', $where),
                'firstMonth' => self::text($budget, 'first_month', $where),
                'months' => self::text($budget, 'months', $where),
                'forecast' => [
                    'firstYear' => self::text($forecast, 'first_year', $where.'.forecast'),
                    'seasons' => self::text($forecast, 'seasons', $where.'.forecast'),
                    'basis' => self::text($forecast, 'basis', $where.'.forecast'),
                    'observations' => self::text($forecast, 'observations', $where.'.forecast'),
                    'horizon' => self::text($forecast, 'horizon', $where.'.forecast'),
                ],
                'products' => $products,
                'materials' => $materials,
                'steps' => self::steps($budget, $where),
            ];
        }

        return new self($budgets);
    }

    /**
     * @param array<mixed> $budget
     *
     * @return Steps
     */
    private static function steps(array $budget, string $where): array
    {
        $cents = static fn (string $euros): string => (string) Money::euros(trim($euros))->cents;
        $cash = null;
        if (\is_array($budget['cash'] ?? null)) {
            $data = $budget['cash'];
            $at = $where.'.cash';
            $terms = ['vatRate' => self::text($data, 'vat_rate', $at)];
            foreach (['collection', 'payment'] as $kind) {
                foreach (array_map('trim', explode(';', self::text($data, $kind, $at))) as $k => $percent) {
                    $terms[$kind.$k] = $percent;
                }
            }
            $opening = [];
            foreach (\is_array($data['opening'] ?? null) ? $data['opening'] : [] as $field => $euros) {
                $opening[(string) $field] = $cents(\is_string($euros) ? $euros : '0');
            }
            $lines = [];
            foreach (\is_array($data['lines'] ?? null) ? $data['lines'] : [] as $line => $text) {
                foreach (explode(';', \is_string($text) ? $text : '') as $m => $euros) {
                    $lines[$line.'.'.$m] = $cents('' === trim($euros) ? '0' : $euros);
                }
            }
            $investments = [];
            foreach (self::list($data, 'investments', $at) as $i => $row) {
                $investments[] = ['label' => self::text($row, 'label', $at.'.investments['.$i.']'), 'date' => self::text($row, 'date', $at.'.investments['.$i.']'), 'amount' => $cents(self::text($row, 'amount', $at.'.investments['.$i.']')), 'years' => self::text($row, 'years', $at.'.investments['.$i.']')];
            }
            $cash = ['terms' => $terms, 'opening' => $opening, 'lines' => $lines, 'investments' => $investments];
        }
        $statements = null;
        if (\is_array($budget['statements'] ?? null)) {
            $data = $budget['statements'];
            $costs = [];
            foreach (\is_array($data['unit_costs'] ?? null) ? $data['unit_costs'] : [] as $code => $euros) {
                $costs[(string) $code] = $cents(\is_string($euros) ? $euros : '0');
            }
            $statements = ['costs' => $costs, 'taxRate' => self::text($data, 'tax_rate', $where.'.statements')];
        }
        $variances = null;
        if (\is_array($budget['variances'] ?? null)) {
            $data = $budget['variances'];
            $at = $where.'.variances';
            $actuals = [];
            foreach (self::list($data, 'actuals', $at) as $i => $row) {
                $actuals[] = ['article' => self::text($row, 'article', $at.'.actuals['.$i.']'), 'quantity' => self::text($row, 'quantity', $at.'.actuals['.$i.']'), 'revenue' => $cents(self::text($row, 'revenue', $at.'.actuals['.$i.']'))];
            }
            $elements = [];
            foreach (self::list($data, 'elements', $at) as $i => $row) {
                $e = $at.'.elements['.$i.']';
                $elements[] = [
                    'label' => self::text($row, 'label', $e),
                    'kind' => self::text($row, 'kind', $e),
                    'stdQuantity' => self::text($row, 'std_quantity', $e),
                    'stdPrice' => $cents(self::text($row, 'std_price', $e)),
                    'actualQuantity' => self::text($row, 'actual_quantity', $e),
                    'actualCost' => $cents(self::text($row, 'actual_cost', $e)),
                    'fixed' => $cents(self::text($row, 'fixed', $e)),
                    'normal' => self::text($row, 'normal', $e),
                ];
            }
            $variances = ['months' => self::text($data, 'months', $at), 'actuals' => $actuals, 'article' => self::text($data, 'article', $at), 'production' => self::text($data, 'production', $at), 'elements' => $elements];
        }
        $tracking = [];
        foreach (\is_array($budget['tracking'] ?? null) ? $budget['tracking'] : [] as $code => $section) {
            $tracking[(string) $code] = \is_string($section) ? $section : '';
        }

        return ['cash' => $cash, 'statements' => $statements, 'variances' => $variances, 'tracking' => $tracking];
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<array<mixed>>
     */
    private static function list(array $data, string $key, string $where): array
    {
        $list = $data[$key] ?? null;
        if (!\is_array($list) || !array_is_list($list)) {
            throw new \InvalidArgumentException(ltrim($where.'.'.$key, '.').' : une liste est attendue.');
        }
        foreach ($list as $index => $item) {
            if (!\is_array($item)) {
                throw new \InvalidArgumentException(ltrim($where.'.'.$key, '.').'['.$index.'] : un dictionnaire est attendu.');
            }
        }

        /* @var list<array<mixed>> $list */
        return $list;
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $key, string $where): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value) || '' === trim($value)) {
            throw new \InvalidArgumentException($where.'.'.$key.' : un texte est attendu.');
        }

        return $value;
    }
}
