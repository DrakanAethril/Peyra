<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Finance\Investment\InvestmentReports;
use App\Service\Finance\Investment\InvestmentRounding;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Twig\Attribute\AsTwigFunction;

/** The figures of an investment study as its screens show them (step 5.5). */
final class InvestmentExtension
{
    /** A discount coefficient, to six decimals. */
    #[AsTwigFunction('coefficient')]
    public function coefficient(BigRational $coefficient): string
    {
        return FrenchFormat::number(InvestmentRounding::coefficient($coefficient));
    }

    /** A figure to two decimals (an IRR in %, an index) as the cell of a table to fill: in hundredths. */
    #[AsTwigFunction('hundredths')]
    public function hundredths(?BigDecimal $value): ?Money
    {
        return null === $value ? null : Money::cents($value->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt());
    }

    /** @param array{years: int, months: int, days: int} $payback */
    #[AsTwigFunction('payback')]
    public function payback(array $payback): string
    {
        return InvestmentReports::payback($payback);
    }
}
