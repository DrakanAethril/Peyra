<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Typed reading of one stored line of an inventory cycle (InventoryRows), pure: what a column holds,
 * or its blank value when the line holds something else.
 *
 * @phpstan-import-type Line from InventoryRows
 */
final class LineValue
{
    /** @param Line $line */
    public static function text(array $line, string $key): string
    {
        $value = $line[$key] ?? '';

        return \is_string($value) ? $value : '';
    }

    /** @param Line $line */
    public static function int(array $line, string $key): int
    {
        $value = $line[$key] ?? 0;

        return \is_int($value) ? $value : 0;
    }

    /** @param Line $line */
    public static function money(array $line, string $key): Money
    {
        return Money::cents(self::int($line, $key));
    }

    /** @param Line $line */
    public static function flag(array $line, string $key): bool
    {
        return true === ($line[$key] ?? false);
    }

    /** @param Line $line */
    public static function date(array $line, string $key): ?\DateTimeImmutable
    {
        $text = self::text($line, $key);

        return '' === $text ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $text) ?: null);
    }

    /** @param Line $line */
    public static function decimal(array $line, string $key): ?BigDecimal
    {
        $text = self::text($line, $key);

        return 1 === preg_match('/^\d+(\.\d+)?$/', $text) ? BigDecimal::of($text) : null;
    }
}
