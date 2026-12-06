<?php

declare(strict_types=1);

namespace App\Service\EInvoicing\Platform;

use App\Service\Shared\Money;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * A payment of an invoice split by VAT rate, as the status 212 Encaissée transmits it (lot 6, step 6.3e,
 * pure; FAQ 10.3: « montant encaissé par taux de TVA »): in proportion to the invoice's totals including
 * tax by rate, each share rounded to the cent half up, the cents the rounding leaves on the rate with the
 * largest total (the first of them on a tie). A payment that settles exactly what is left of the invoice
 * gives each rate what it has left, so that the sum declared at a rate never passes its total.
 */
final class PaymentByRate
{
    /**
     * @param array<array-key, Money> $totalsByRate the invoice's total including tax, VAT rate (« 20 », « 5.5 ») => amount
     * @param array<array-key, Money> $collected    what the earlier 212 statuses declared, by rate
     *
     * @return array<string, Money> rate => share, in the order of $totalsByRate, rates with nothing left to declare omitted
     */
    public static function split(Money $amount, array $totalsByRate, array $collected = []): array
    {
        $left = [];
        foreach ($totalsByRate as $rate => $total) {
            $rest = $total->minus($collected[$rate] ?? Money::zero());
            if ($rest->isPositive()) {
                $left[(string) $rate] = $rest;
            }
        }
        if ($amount->equals(Money::sum($left))) {
            return $left;
        }
        $whole = Money::sum($totalsByRate);
        if (!$amount->isPositive() || !$whole->isPositive()) {
            return [];
        }
        $shares = [];
        $largest = null;
        foreach ($totalsByRate as $rate => $total) {
            $rate = (string) $rate;
            if (!$total->isPositive()) {
                continue;
            }
            $shares[$rate] = Money::cents(BigInteger::of($amount->cents)->multipliedBy($total->cents)->toBigDecimal()->dividedBy($whole->cents, 0, RoundingMode::HalfUp)->toBigInteger()->toInt());
            if (null === $largest || $total->compareTo($totalsByRate[$largest]) > 0) {
                $largest = $rate;
            }
        }
        if (null !== $largest) {
            $shares[$largest] = $shares[$largest]->plus($amount->minus(Money::sum($shares)));
        }

        return array_filter($shares, static fn (Money $share): bool => !$share->isZero());
    }
}
