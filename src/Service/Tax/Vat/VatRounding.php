<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The one fiscal rounding of the VAT return (lot 3 rule « déclaration à l'euro le plus proche »): an
 * amount in cents to whole euros, half away from zero (0,50 € counts for one euro, -0,50 € for minus
 * one). Every base and every tax of the CA3 goes through it once, line by line; totals add the
 * rounded lines. Pure.
 */
final class VatRounding
{
    public static function euros(int $cents): int
    {
        $sign = $cents < 0 ? -1 : 1;
        $absolute = abs($cents);

        return $sign * intdiv($absolute + 50, 100);
    }
}
