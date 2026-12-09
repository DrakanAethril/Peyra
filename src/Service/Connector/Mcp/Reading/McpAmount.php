<?php

declare(strict_types=1);

namespace App\Service\Connector\Mcp\Reading;

use App\Service\Shared\Money;

/** How an amount crosses the connector: a text of euros with two decimals, « 1234.50 » (never a number, never a float). */
final class McpAmount
{
    public static function text(Money $amount): string
    {
        return (string) $amount->toDecimal();
    }
}
