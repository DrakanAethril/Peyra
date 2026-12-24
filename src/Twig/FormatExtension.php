<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Twig\Attribute\AsTwigFilter;

/**
 * The French formats of design-ux.md § 6.6 as Twig filters (App\Service\Shared\FrenchFormat holds
 * the rules). An amount is a Money or a whole number of cents; null prints nothing.
 *
 *     {{ line.debit|amount_cell }}   {{ total|amount }}   {{ due|amount_eur }}   {{ balance|balance }}
 *     {{ rate|percent }}   {{ entry.date|date_fr }}   {{ entry.date|day_month(2026) }}
 */
final class FormatExtension
{
    #[AsTwigFilter('amount')]
    public static function amount(Money|int|null $amount): string
    {
        return null === $amount ? '' : FrenchFormat::amount(self::money($amount));
    }

    #[AsTwigFilter('amount_cell')]
    public static function amountCell(Money|int|null $amount): string
    {
        return null === $amount ? '' : FrenchFormat::amountCell(self::money($amount));
    }

    #[AsTwigFilter('amount_eur')]
    public static function amountInEuros(Money|int|null $amount): string
    {
        return null === $amount ? '' : FrenchFormat::amountInEuros(self::money($amount));
    }

    #[AsTwigFilter('balance')]
    public static function balance(Money|int|null $debitMinusCredit): string
    {
        return null === $debitMinusCredit ? '' : FrenchFormat::balance(self::money($debitMinusCredit));
    }

    #[AsTwigFilter('whole_euros')]
    public static function wholeEuros(?int $euros): string
    {
        return null === $euros ? '' : FrenchFormat::wholeEuros($euros);
    }

    #[AsTwigFilter('percent')]
    public static function percent(BigNumber|int|string|null $rate): string
    {
        return null === $rate ? '' : FrenchFormat::percent($rate);
    }

    /** « 20 % » for the fraction 0.20: a rate stored as a fraction (a convention's clause), shown in percent. */
    #[AsTwigFilter('fraction_percent')]
    public static function fractionPercent(BigNumber|int|string|null $fraction): string
    {
        return null === $fraction ? '' : FrenchFormat::percent(BigDecimal::of($fraction)->multipliedBy(100));
    }

    /** « 48 060 », « 12,4 »: a number with the decimals it has (a quantity of units of work, a rate). */
    #[AsTwigFilter('decimal')]
    public static function decimal(BigNumber|int|string|null $value): string
    {
        return null === $value ? '' : FrenchFormat::number($value);
    }

    #[AsTwigFilter('quantity')]
    public static function quantity(BigNumber|int|string|null $quantity, int $scale = 2): string
    {
        return null === $quantity ? '' : FrenchFormat::quantity($quantity, $scale);
    }

    #[AsTwigFilter('hours')]
    public static function hours(BigNumber|int|string|null $hours): string
    {
        return null === $hours ? '' : FrenchFormat::hours($hours);
    }

    #[AsTwigFilter('date_fr')]
    public static function date(?\DateTimeInterface $date): string
    {
        return null === $date ? '' : FrenchFormat::date($date);
    }

    #[AsTwigFilter('day_month')]
    public static function dayMonth(?\DateTimeInterface $date, int $shownYear): string
    {
        return null === $date ? '' : FrenchFormat::dayMonth($date, $shownYear);
    }

    #[AsTwigFilter('date_chip')]
    public static function chipDate(?\DateTimeInterface $date): string
    {
        return null === $date ? '' : FrenchFormat::chipDate($date);
    }

    #[AsTwigFilter('date_long')]
    public static function longDate(?\DateTimeInterface $date): string
    {
        return null === $date ? '' : FrenchFormat::longDate($date);
    }

    #[AsTwigFilter('siret')]
    public static function siret(?string $siret): string
    {
        return null === $siret ? '' : FrenchFormat::siret($siret);
    }

    #[AsTwigFilter('period')]
    public static function period(?\DateTimeInterface $date): string
    {
        return null === $date ? '' : FrenchFormat::period($date);
    }

    #[AsTwigFilter('of_period')]
    public static function ofPeriod(?\DateTimeInterface $date): string
    {
        return null === $date ? '' : FrenchFormat::ofPeriod($date);
    }

    #[AsTwigFilter('clock')]
    public static function clock(?\DateTimeInterface $time): string
    {
        return null === $time ? '' : FrenchFormat::clock($time);
    }

    #[AsTwigFilter('duration')]
    public static function duration(?int $minutes): string
    {
        return null === $minutes ? '' : FrenchFormat::duration($minutes);
    }

    /**
     * A text a person typed (a mission's statement), so that no line ends inside « 104 960,00 € » nor before a French punctuation
     * mark: plain spaces become no-break ones, nothing else changes.
     */
    #[AsTwigFilter('unbroken')]
    public static function unbroken(?string $text): string
    {
        return preg_replace(['/(?<=\d) (?=\d{3}(?!\d))/u', '/ (?=[€%:;?!»])|(?<=«) /u'], ["\u{202F}", "\u{00A0}"], $text ?? '') ?? (string) $text;
    }

    private static function money(Money|int $amount): Money
    {
        return $amount instanceof Money ? $amount : Money::cents($amount);
    }
}
