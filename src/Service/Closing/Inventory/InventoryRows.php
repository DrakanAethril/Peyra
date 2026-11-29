<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory;

use App\Service\Shared\DateValue;
use Brick\Math\BigDecimal;

/**
 * Reads the lines of an inventory cycle's form (step 3.5), pure: each posted line's texts by the
 * column's type - an amount and a percentage are the whole cents the amount field carries, a day its
 * ISO text, a decimal « 1,0850 » becomes « 1.085 » - and a line where nothing is typed is dropped
 * (choices and boxes alone do not make a line). A column a line must fill and left empty, or a value
 * that does not read, is an error by line index and key; the line keeps what was typed so the form
 * shows it again.
 *
 * @phpstan-type Line array<string, string|int|bool>
 */
final class InventoryRows
{
    /**
     * @param list<InventoryField>         $fields
     * @param list<array<string, string>> $posted
     *
     * @return array{lines: list<Line>, errors: array<int, array<string, string>>}
     */
    public static function read(array $fields, array $posted): array
    {
        $lines = [];
        $errors = [];
        foreach ($posted as $row) {
            $line = [];
            $faults = [];
            $typed = false;
            foreach ($fields as $field) {
                $text = trim($row[$field->key] ?? '');
                [$value, $fault] = self::value($field, $text);
                $line[$field->key] = $value;
                if (null !== $fault) {
                    $faults[$field->key] = $fault;
                }
                if (!\in_array($field->type, [InventoryFieldType::Choice, InventoryFieldType::Flag], true) && $value !== $field->blank()) {
                    $typed = true;
                }
            }
            if (!$typed && [] === $faults) {
                continue;
            }
            foreach ($fields as $field) {
                if ($field->required && $line[$field->key] === $field->blank() && !isset($faults[$field->key])) {
                    $faults[$field->key] = \sprintf('« %s » est à renseigner.', $field->label);
                }
            }
            if ([] !== $faults) {
                $errors[\count($lines)] = $faults;
            }
            $lines[] = $line;
        }

        return ['lines' => $lines, 'errors' => $errors];
    }

    /**
     * A stored line with every column, missing ones at their blank value (a line stored before a column
     * was added, a typed value of the wrong kind).
     *
     * @param list<InventoryField> $fields
     * @param array<mixed>         $stored
     *
     * @return Line
     */
    public static function complete(array $fields, array $stored): array
    {
        $line = [];
        foreach ($fields as $field) {
            $value = $stored[$field->key] ?? null;
            $blank = $field->blank();
            $line[$field->key] = (\is_int($blank) && \is_int($value)) || (\is_bool($blank) && \is_bool($value)) || (\is_string($blank) && \is_string($value)) ? $value : $blank;
        }

        return $line;
    }

    /** @return array{0: string|int|bool, 1: ?string} the value kept and the fault, if any */
    private static function value(InventoryField $field, string $text): array
    {
        switch ($field->type) {
            case InventoryFieldType::Amount:
            case InventoryFieldType::Hundredths:
                if ('' === $text) {
                    return [0, null];
                }

                return 1 === preg_match('/^-?\d{1,15}$/', $text) ? [(int) $text, null] : [0, 'Montant illisible.'];
            case InventoryFieldType::Count:
                if ('' === $text) {
                    return [0, null];
                }

                return 1 === preg_match('/^\d{1,4}$/', $text) ? [(int) $text, null] : [0, 'Nombre entier attendu.'];
            case InventoryFieldType::Date:
                if ('' === $text) {
                    return ['', null];
                }
                $day = DateValue::parse($text);

                return null === $day ? ['', 'Date illisible.'] : [$day->format('Y-m-d'), null];
            case InventoryFieldType::Decimal:
                $decimal = str_replace([',', ' ', "\u{202F}", "\u{00A0}"], ['.', '', '', ''], $text);
                if ('' === $decimal) {
                    return ['', null];
                }
                if (1 !== preg_match('/^\d{1,9}(\.\d{1,6})?$/', $decimal)) {
                    return [$text, 'Nombre décimal attendu (six décimales au plus).'];
                }

                return [BigDecimal::of($decimal)->strippedOfTrailingZeros()->toString(), null];
            case InventoryFieldType::Choice:
                $values = array_column($field->options, 'value');

                return \in_array($text, $values, true) ? [$text, null] : [$field->blank(), null];
            case InventoryFieldType::Flag:
                return ['' !== $text && '0' !== $text, null];
            case InventoryFieldType::Account:
                if ('' === $text) {
                    return ['', null];
                }

                return 1 === preg_match('/^\d{3,8}$/', $text) ? [$text, null] : [$text, 'Numéro de compte de 3 à 8 chiffres.'];
            case InventoryFieldType::ThirdParty:
                return [mb_strtoupper(mb_substr($text, 0, 17)), null];
            default:
                return [mb_substr(preg_replace('/\s+/u', ' ', $text) ?? '', 0, 120), null];
        }
    }
}
