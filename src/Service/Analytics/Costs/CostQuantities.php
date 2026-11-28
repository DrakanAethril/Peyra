<?php

declare(strict_types=1);

namespace App\Service\Analytics\Costs;

use App\Service\Shared\DecimalParseError;
use App\Service\Shared\DecimalParser;
use Brick\Math\BigDecimal;

/**
 * The text of quantities by code in a cost study (lot 5, step 5.2), read by a pure function: a
 * product's materials (« MP004:12,4 MP014:1,18 », per unit produced) and the units of work it
 * consumes (« ATELIER:9 BUREAU_ETUDES:3 »). Tokens separated by spaces, each `CODE:quantité`, the
 * quantity positive, a code named once.
 */
final class CostQuantities
{
    /** @return array{values: list<array{code: string, quantity: BigDecimal}>, error: ?string} */
    public static function parse(string $text): array
    {
        $values = [];
        $seen = [];
        foreach (preg_split('/\s+/', mb_strtoupper(trim($text)), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (1 !== preg_match('/^([A-Z][A-Z0-9_]{0,19}|[0-9][A-Z0-9]{0,11}):(.+)$/', $token, $match)) {
                return ['values' => [], 'error' => \sprintf('« %s » ne se lit pas : écrivez CODE:quantité, par exemple MP004:12,4.', $token)];
            }
            try {
                $quantity = DecimalParser::parse($match[2]);
            } catch (DecimalParseError $error) {
                return ['values' => [], 'error' => \sprintf('%s : %s', $match[1], $error->getMessage())];
            }
            if (!$quantity->isPositive()) {
                return ['values' => [], 'error' => \sprintf('La quantité de %s est positive.', $match[1])];
            }
            if (isset($seen['#'.$match[1]])) {
                return ['values' => [], 'error' => \sprintf('%s est nommé deux fois.', $match[1])];
            }
            $seen['#'.$match[1]] = true;
            $values[] = ['code' => $match[1], 'quantity' => $quantity];
        }

        return ['values' => $values, 'error' => null];
    }

    /** The text written back the same way: « MP004:12,4 ATELIER:9 ». */
    public static function text(string $text): string
    {
        $parsed = self::parse($text);
        if (null !== $parsed['error']) {
            return trim($text);
        }

        return implode(' ', array_map(static fn (array $value): string => $value['code'].':'.str_replace('.', ',', (string) $value['quantity']->strippedOfTrailingZeros()), $parsed['values']));
    }
}
