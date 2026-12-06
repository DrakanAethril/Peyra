<?php

declare(strict_types=1);

namespace App\Service\Document\Generator;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * One line of an invoice to generate (step 2.1b): what is sold, how many, at what price excluding
 * tax and at what VAT rate. A discount or a credit is a line of negative price (« Remise 5 % »,
 * 1 × −138,00) - or, since step 6.3f, a percentage of the line (« remise 5 % », BG-27 of a
 * Factur-X), with its unit (« m³ », BT-130). Its gross amount is the quantity times the price,
 * rounded half up to the cent; its discount that gross times the percentage, rounded half up; its
 * amount the gross less the discount.
 */
final readonly class InvoiceLine
{
    public function __construct(
        public string $designation,
        public BigDecimal $quantity,
        public Money $unitPrice,
        public BigDecimal $rate,
        public string $unit = '',
        public ?BigDecimal $discount = null,
    ) {
    }

    public function gross(): Money
    {
        return $this->unitPrice->times($this->quantity, RoundingMode::HalfUp);
    }

    public function discountAmount(): Money
    {
        return null === $this->discount ? Money::zero() : $this->gross()->times($this->discount->dividedBy(100, 5), RoundingMode::HalfUp);
    }

    public function amount(): Money
    {
        return $this->gross()->minus($this->discountAmount());
    }

    /** The same line at another unit price (the anomaly « prix différent de la commande »). */
    public function pricedAt(Money $unitPrice): self
    {
        return new self($this->designation, $this->quantity, $unitPrice, $this->rate, $this->unit, $this->discount);
    }

    /** @return array{designation: string, quantity: string, unitPrice: int, rate: string, unit?: string, discount?: string} */
    public function toArray(): array
    {
        $line = [
            'designation' => $this->designation,
            'quantity' => (string) $this->quantity->strippedOfTrailingZeros(),
            'unitPrice' => $this->unitPrice->cents,
            'rate' => (string) $this->rate->strippedOfTrailingZeros(),
        ];
        if ('' !== $this->unit) {
            $line['unit'] = $this->unit;
        }
        if (null !== $this->discount) {
            $line['discount'] = (string) $this->discount->strippedOfTrailingZeros();
        }

        return $line;
    }
}
