<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Closing\Inventory\EntryLines;
use App\Service\Closing\Inventory\InventoryComputation;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryField;
use App\Service\Closing\Inventory\InventoryFieldType;
use App\Service\Closing\Inventory\InventoryTable;
use App\Service\Closing\Inventory\LineValue;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * Titres (step 3.5), pure: one line per line of securities (titres de participation 26, autres titres
 * immobilisés 27, valeurs mobilières de placement 50) with its cost and its value at the last day; the
 * depreciation needed is the cost less the value when the value is lower, and the entry moves the
 * depreciation account (29… for 26 and 27, 59… for 50) from what it was - dotation 6866 / reprise 7866.
 * A latent gain is never recorded.
 */
final class SecuritiesAssistant implements InventoryAssistant
{
    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Securities;
    }

    public function explanation(): string
    {
        return 'Une ligne par ligne de titres : son compte (26, 27 ou 50), son coût d’acquisition, sa valeur d’inventaire au dernier jour (cours moyen du dernier mois pour des titres cotés) et la dépréciation déjà constituée. Seule une moins-value latente se déprécie ; une plus-value ne se comptabilise pas.';
    }

    public function fields(InventoryContext $context): array
    {
        return [
            new InventoryField('label', 'Titres', InventoryFieldType::Text, true),
            new InventoryField('account', 'Compte', InventoryFieldType::Account, true),
            new InventoryField('cost', 'Coût d’acquisition', InventoryFieldType::Amount, true),
            new InventoryField('value', 'Valeur d’inventaire', InventoryFieldType::Amount),
            new InventoryField('previous', 'Dépréciation antérieure', InventoryFieldType::Amount),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $account = LineValue::text($line, 'account');
            if ('' !== $account && null === self::depreciation($account)) {
                $errors[$index]['account'] = 'Un compte de titres (26, 27 ou 50) est attendu.';
            }
            if (LineValue::int($line, 'cost') < 0 || LineValue::int($line, 'value') < 0 || LineValue::int($line, 'previous') < 0) {
                $errors[$index]['cost'] = 'Les montants sont positifs.';
            }
        }

        return $errors;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $entry = new EntryLines();
        $rows = [];
        $total = ['cost' => Money::zero(), 'value' => Money::zero(), 'needed' => Money::zero(), 'previous' => Money::zero()];
        foreach ($lines as $line) {
            $account = LineValue::text($line, 'account');
            $depreciation = self::depreciation($account);
            if (null === $depreciation) {
                continue;
            }
            $depreciation = $context->account($depreciation);
            $placement = str_starts_with($account, '50');
            $cost = LineValue::money($line, 'cost');
            $value = LineValue::money($line, 'value');
            $previous = LineValue::money($line, 'previous');
            $needed = $value->compareTo($cost) < 0 ? $cost->minus($value) : Money::zero();
            $change = $needed->minus($previous);
            $change->isNegative()
                ? $entry->debit($depreciation, $change->abs())->credit($context->account($placement ? '786650' : '786620'), $change->abs())
                : $entry->debit($context->account($placement ? '686650' : '686620'), $change)->credit($depreciation, $change);
            $rows[] = [LineValue::text($line, 'label'), $account.' / '.$depreciation, $cost, $value, $needed, $previous, $change->isPositive() ? $change : null, $change->isNegative() ? $change->abs() : null];
            foreach (['cost' => $cost, 'value' => $value, 'needed' => $needed, 'previous' => $previous] as $key => $amount) {
                $total[$key] = $total[$key]->plus($amount);
            }
        }

        return new InventoryComputation([
            new InventoryTable('Titres au '.FrenchFormat::date($context->end), [
                ['label' => 'Titres', 'numeric' => false],
                ['label' => 'Comptes', 'numeric' => false],
                ['label' => 'Coût', 'numeric' => true],
                ['label' => 'Valeur d’inventaire', 'numeric' => true],
                ['label' => 'Dépréciation nécessaire', 'numeric' => true],
                ['label' => 'Antérieure', 'numeric' => true],
                ['label' => 'Dotation', 'numeric' => true],
                ['label' => 'Reprise', 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', null, $total['cost'], $total['value'], $total['needed'], $total['previous'], null, null]),
        ], $entry->all());
    }

    /** The depreciation account of a securities account (271000 → 297100, 503000 → 590300), null for another account. */
    public static function depreciation(string $account): ?string
    {
        if (str_starts_with($account, '26') || str_starts_with($account, '27')) {
            return substr('29'.substr($account, 1), 0, \strlen($account));
        }

        return str_starts_with($account, '50') ? substr('59'.substr($account, 1), 0, \strlen($account)) : null;
    }
}
