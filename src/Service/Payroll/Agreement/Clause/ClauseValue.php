<?php

declare(strict_types=1);

namespace App\Service\Payroll\Agreement\Clause;

use App\Service\Regulatory\RegulatoryTree;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Typed readings of a clause's leaves, for the clause classes. Their value has been checked by
 * AgreementClauseForms before it is read (AgreementTerms::at()): a leaf of the wrong kind here is a
 * bug, never a person's input.
 *
 * @internal
 */
final class ClauseValue
{
    /** @return array<string, mixed> */
    public static function map(mixed $node): array
    {
        if (!\is_array($node)) {
            throw new \LogicException('A clause field expected a map.');
        }
        $map = [];
        foreach ($node as $name => $child) {
            $map[(string) $name] = $child;
        }

        return $map;
    }

    /** @return list<mixed> */
    public static function list(mixed $node): array
    {
        if (!\is_array($node) || !array_is_list($node)) {
            throw new \LogicException('A clause field expected a list.');
        }

        return $node;
    }

    public static function decimal(mixed $node): BigDecimal
    {
        if (!\is_string($node) || !RegulatoryTree::isNumber($node)) {
            throw new \LogicException('A clause field expected a number.');
        }

        return BigDecimal::of($node);
    }

    public static function integer(mixed $node): int
    {
        return self::decimal($node)->toInt();
    }

    public static function money(mixed $node): Money
    {
        return Money::euros(self::decimal($node), RoundingMode::Unnecessary);
    }

    /** 0.20 for « 20.00 »: a rate written in percent, as a fraction (like RegulatorySnapshot::rate()). */
    public static function rate(mixed $node): BigDecimal
    {
        $percent = self::decimal($node);

        return $percent->dividedBy(100, $percent->getScale() + 2);
    }

    /**
     * An exact fraction: « 0.2 » is 1/5, and a third or two written with six decimals or more
     * (« 0.333333 », « 0.666667 », « 1.333333 ») is the third it stands for - a convention's « 1/3 de
     * mois » is never 0,333333 of a month.
     */
    public static function fraction(mixed $node): BigRational
    {
        $decimal = self::decimal($node);
        if ($decimal->getScale() >= 6) {
            $thirds = $decimal->multipliedBy(3);
            $nearest = $thirds->toScale(0, RoundingMode::HalfUp);
            if ($thirds->minus($nearest)->abs()->isLessThanOrEqualTo(BigDecimal::ofUnscaledValue(3, $decimal->getScale()))) {
                return BigRational::ofFraction($nearest->toBigInteger(), 3);
            }
        }

        return BigRational::of($decimal);
    }

    public static function text(mixed $node): string
    {
        if (!\is_string($node) || RegulatoryTree::isNumber($node)) {
            throw new \LogicException('A clause field expected a word.');
        }

        return $node;
    }

    /** @return list<string> */
    public static function texts(mixed $node): array
    {
        return array_map(self::text(...), self::list($node));
    }

    public static function boolean(mixed $node): bool
    {
        if (!\is_bool($node)) {
            throw new \LogicException('A clause field expected true or false.');
        }

        return $node;
    }
}
