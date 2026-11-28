<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The CA3 as a person types it (levels B, A and 0, and the refund asked at every level): whole euros,
 * spaces allowed between thousands, no cents - the form is « à l'euro ». Pure.
 */
final class Ca3Input
{
    public const string FAULT = 'Montant à l’euro, sans centimes (par exemple 9 720).';

    /**
     * @param array<string, string> $posted field name (base_08, tax_08…) => text typed
     *
     * @return array{values: array<string, Ca3Value>, errors: array<string, string>} errors by field name
     */
    public static function read(Ca3Form $form, array $posted, bool $refundOnly = false): array
    {
        $values = [];
        $errors = [];
        foreach ($form->groups as $group) {
            foreach ($group['lines'] as $line) {
                if (!$line->isEntered() || ($refundOnly && $line->line !== $form->role('refund'))) {
                    continue;
                }
                $base = $line->hasBase() ? self::euros($posted['base_'.$line->line] ?? '', 'base_'.$line->line, $errors) : null;
                $tax = $line->hasTax() ? self::euros($posted['tax_'.$line->line] ?? '', 'tax_'.$line->line, $errors) : null;
                if (null !== $base || null !== $tax) {
                    $values[$line->line] = new Ca3Value($base, $tax);
                }
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /** @param array<string, string> $errors */
    private static function euros(string $text, string $field, array &$errors): ?int
    {
        $text = trim(str_replace([' ', "\u{202F}", "\u{00A0}", '−'], ['', '', '', '-'], $text));
        if ('' === $text) {
            return null;
        }
        if (1 !== preg_match('/^-?\d{1,12}$/', $text)) {
            $errors[$field] = self::FAULT;

            return null;
        }

        return (int) $text;
    }
}
