<?php

declare(strict_types=1);

namespace App\Service\Tax\Corporate;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;

/**
 * The one fiscal rounding of the corporate tax (lot 3 rule « déclaration à l'euro le plus proche »,
 * art. 1724 of the CGI): bases and amounts of tax to whole euros, half away from zero - 0,50 € counts
 * for one euro. A line read from the books (cents) is rounded once; a tax worked out from a base and
 * a rate, an instalment, the deficit imputed beyond the ceiling are rounded once, when they are made.
 * Pure.
 */
final class CorporateTaxRounding
{
    /** An amount of the books, in cents, to whole euros. */
    public static function euros(int $cents): int
    {
        return self::whole(BigDecimal::of($cents)->dividedBy(100, 2));
    }

    /** An exact amount in euros (a base times a rate, a fraction of a tax) to whole euros. */
    public static function whole(BigNumber $euros): int
    {
        return $euros->toScale(0, RoundingMode::HalfUp)->toInt();
    }
}
