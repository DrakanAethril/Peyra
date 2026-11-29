<?php

declare(strict_types=1);

namespace App\Service\Finance\Dashboard;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * The dossier's dashboard indicators over one window (lot 5, step 5.7): a pure function of the books'
 * figures (AccountFigures), the window's number of calendar days and the normal VAT rate of the
 * millésime (percent), each formula written once in IndicatorKey::formula().
 *
 * The delays are the BTS's ratio: what is owed at the end of the window over the window's credit
 * sales or purchases taken TTC at the normal rate, times the window's days, rounded to the day half
 * up. Without sales (or purchases) over the window, or without a rate, no delay.
 */
final class DashboardIndicators
{
    /** Accounts of the purchases consumed in the gross margin: materials, supplies, goods, their stock variations and their discounts. */
    public const array CONSUMED = ['601', '602', '603', '607', '6091', '6092', '6097'];
    /** Accounts of the credit purchases the supplier delay is read against. */
    public const array PURCHASES = ['60', '61', '62'];

    /** @return list<Indicator> in IndicatorKey's order */
    public static function compute(AccountFigures $figures, int $days, ?BigDecimal $vatRate): array
    {
        $sales = $figures->moved(['70'])->negated();
        $receivables = $figures->balance(['411', '413', '416', '418']);
        $payables = $figures->balance(['401', '403', '408'])->negated();
        $purchases = $figures->moved(self::PURCHASES, ['603']);

        return [
            new Indicator(IndicatorKey::Sales, $sales),
            new Indicator(IndicatorKey::Margin, $sales->minus($figures->moved(self::CONSUMED))),
            new Indicator(IndicatorKey::Cash, $figures->balance(['51', '53'])),
            new Indicator(IndicatorKey::Receivables, $receivables),
            self::delay(IndicatorKey::CustomerDays, $receivables, $sales, $days, $vatRate, 'pas de chiffre d’affaires sur la période'),
            new Indicator(IndicatorKey::Payables, $payables),
            self::delay(IndicatorKey::SupplierDays, $payables, $purchases, $days, $vatRate, 'pas d’achats sur la période'),
            new Indicator(IndicatorKey::Payroll, $figures->moved(['64'])),
        ];
    }

    /** The change from a previous window: the difference, and its share of the previous figure in percent (one decimal) when that one is not zero. */
    public static function change(Indicator $current, ?Indicator $previous): ?IndicatorChange
    {
        if (null === $previous || null === $current->value || null === $previous->value) {
            return null;
        }
        $now = $current->value instanceof Money ? $current->value->cents : $current->value;
        $before = $previous->value instanceof Money ? $previous->value->cents : $previous->value;
        $difference = $current->value instanceof Money && $previous->value instanceof Money
            ? $current->value->minus($previous->value)
            : $now - $before;
        $percent = 0 === $before ? null : BigRational::of($now - $before)->dividedBy(abs($before))->multipliedBy(100)->toScale(1, RoundingMode::HalfUp);

        return new IndicatorChange($difference, $percent);
    }

    private static function delay(IndicatorKey $key, Money $outstanding, Money $base, int $days, ?BigDecimal $vatRate, string $without): Indicator
    {
        if (null === $vatRate) {
            return new Indicator($key, null, 'taux normal de TVA inconnu à la date du dossier');
        }
        if (!$base->isPositive() || $days < 1) {
            return new Indicator($key, null, $without);
        }
        $taxed = BigRational::of($base->cents)->multipliedBy(BigRational::of($vatRate)->dividedBy(100)->plus(1));

        return new Indicator($key, BigRational::of($outstanding->cents)->dividedBy($taxed)->multipliedBy($days)->toScale(0, RoundingMode::HalfUp)->toInt());
    }
}
