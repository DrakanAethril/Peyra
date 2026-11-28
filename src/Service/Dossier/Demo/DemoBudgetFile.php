<?php

declare(strict_types=1);

namespace App\Service\Dossier\Demo;

use App\Service\Shared\Money;
use Symfony\Component\Yaml\Yaml;

/**
 * `fixtures/demo/budgets.yaml` read and checked for its shape (lot 5, step 5.3): each budget's
 * months, its sales forecast, its products and its materials, as the rows Budgets takes (prices in
 * cents, a month's quantities as `s0`…, `f0`…). What they say is Budgets' to check: a refusal fails
 * the installation.
 */
final readonly class DemoBudgetFile
{
    /**
     * @param list<array{label: string, firstMonth: string, months: string, forecast: array{firstYear: string, seasons: string, basis: string, observations: string, horizon: string}, products: list<array<string, string>>, materials: list<array<string, string>>}> $budgets
     */
    private function __construct(public array $budgets)
    {
    }

    public static function read(string $path): self
    {
        $data = Yaml::parseFile($path);
        if (!\is_array($data)) {
            throw new \InvalidArgumentException($path.' : un dictionnaire est attendu.');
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
                    'materials' => self::text($product, 'materials', $at),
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
            ];
        }

        return new self($budgets);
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
