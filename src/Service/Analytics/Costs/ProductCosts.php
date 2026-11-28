<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

/**
 * The costs of one product of a full-cost study (lot 5, step 5.2), in the order a student draws
 * them: purchase cost of the materials consumed, production cost, the finished product's stock
 * (its CMUP and the production cost of the units sold), cost price, analytic result.
 */
final readonly class ProductCosts
{
    /**
     * @param list<CostLine> $purchase
     * @param list<CostLine> $production
     * @param list<CostLine> $stock
     * @param list<CostLine> $costPrice
     * @param list<CostLine> $result
     */
    public function __construct(
        public CostProduct $product,
        public array $purchase,
        public array $production,
        public array $stock,
        public array $costPrice,
        public array $result,
    ) {
    }

    /** @return array<string, list<CostLine>> the tables, by title */
    public function tables(): array
    {
        return [
            'Coût d’achat des matières consommées' => $this->purchase,
            'Coût de production' => $this->production,
            'Stock du produit fini' => $this->stock,
            'Coût de revient' => $this->costPrice,
            'Résultat analytique' => $this->result,
        ];
    }

    public function resultLine(): CostLine
    {
        return $this->result[\count($this->result) - 1];
    }

    public function salesLine(): CostLine
    {
        return $this->result[0];
    }

    public function costPriceLine(): CostLine
    {
        return $this->costPrice[\count($this->costPrice) - 1];
    }
}
