<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Closing\Inventory\EntryLines;
use App\Service\Closing\Inventory\InventoryComputation;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryField;
use App\Service\Closing\Inventory\InventoryFieldType;
use App\Service\Closing\Inventory\InventoryRounding;
use App\Service\Closing\Inventory\InventoryTable;
use App\Service\Closing\Inventory\LineValue;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * Créances clients (step 3.5), pure: one line per customer whose receivable is in doubt or lost, with
 * the receivable including VAT and its VAT rate (the millésime's rates); the amount excluding VAT is
 * TTC × 100 ÷ (100 + taux), half up.
 *
 * - **douteuse**: transferred from the customer's account to 416 (unless already there), and
 *   depreciated by the loss expected on the amount excluding VAT - the dotation (6817 / 491) or the
 *   reprise (491 / 7817) is what moves the depreciation from what it was;
 * - **irrécouvrable**: the amount excluding VAT lost (654), the VAT given back (44571), the receivable
 *   out of 416 or the customer's account; its former depreciation written back.
 */
final class ReceivablesAssistant implements InventoryAssistant
{
    public const string DOUBTFUL = '416000';
    public const string DEPRECIATION = '491000';
    public const string DOTATION = '681740';
    public const string REPRISE = '781740';
    public const string LOSS = '654000';
    public const string COLLECTED_VAT = '445710';

    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Receivables;
    }

    public function explanation(): string
    {
        return 'Une ligne par client dont la créance est douteuse ou perdue : la créance TTC, son taux de TVA, la perte probable (en % du HT) et la dépréciation déjà constituée. Une créance douteuse passe en 416 (sauf si elle y est déjà) et la dépréciation est ajustée ; une créance irrécouvrable sort, sa TVA est récupérée et sa dépréciation reprise.';
    }

    public function fields(InventoryContext $context): array
    {
        $rates = array_map(static fn (string $rate): array => ['value' => $rate, 'label' => FrenchFormat::percent(BigDecimal::of($rate))], $context->vatRates);

        return [
            new InventoryField('thirdParty', 'Client', InventoryFieldType::ThirdParty, true),
            new InventoryField('status', 'Situation', InventoryFieldType::Choice, false, [['value' => 'doubtful', 'label' => 'Douteuse'], ['value' => 'lost', 'label' => 'Irrécouvrable']]),
            new InventoryField('amount', 'Créance TTC', InventoryFieldType::Amount, true),
            new InventoryField('rate', 'TVA', InventoryFieldType::Choice, false, [...$rates, ['value' => '0', 'label' => 'Sans TVA']]),
            new InventoryField('already', 'Déjà en 416', InventoryFieldType::Flag),
            new InventoryField('loss', 'Perte probable (% du HT)', InventoryFieldType::Hundredths),
            new InventoryField('previous', 'Dépréciation antérieure', InventoryFieldType::Amount),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $code = LineValue::text($line, 'thirdParty');
            $party = $context->party($code);
            if ('' !== $code && (null === $party || !$party->customer || null === $party->account)) {
                $errors[$index]['thirdParty'] = \sprintf('%s n’est pas un client tenu sur un compte du dossier.', $code);
            }
            if (LineValue::int($line, 'amount') < 0 || LineValue::int($line, 'previous') < 0) {
                $errors[$index]['amount'] = 'Les montants sont positifs.';
            }
            $loss = LineValue::int($line, 'loss');
            if ($loss < 0 || $loss > 10000) {
                $errors[$index]['loss'] = 'Une perte probable est comprise entre 0 et 100 %.';
            }
        }

        return $errors;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $entry = new EntryLines();
        $rows = [];
        $doubtful = $context->account(self::DOUBTFUL);
        $depreciation = $context->account(self::DEPRECIATION);
        $sum = static fn (array $rows, int $at): Money => Money::sum(array_map(static fn (array $row): Money => $row[$at] instanceof Money ? $row[$at] : Money::zero(), $rows));
        foreach ($lines as $line) {
            $party = $context->party(LineValue::text($line, 'thirdParty'));
            if (null === $party) {
                continue;
            }
            [$cell, $cellParty] = $party->ownCells();
            $including = LineValue::money($line, 'amount');
            $excluding = InventoryRounding::excludingVat($including, BigDecimal::of(LineValue::text($line, 'rate') ?: '0'));
            $vat = $including->minus($excluding);
            $already = LineValue::flag($line, 'already');
            $previous = LineValue::money($line, 'previous');
            if ('lost' === LineValue::text($line, 'status')) {
                $entry->debit($context->account(self::LOSS), $excluding)->debit($context->account(self::COLLECTED_VAT), $vat);
                $already ? $entry->credit($doubtful, $including, $party->reference()) : $entry->credit($cell, $including, $cellParty);
                $entry->debit($depreciation, $previous)->credit($context->account(self::REPRISE), $previous);
                $rows[] = [$party->code.' '.$party->name, 'Irrécouvrable', $including, $excluding, null, $previous, null, $previous->isZero() ? null : $previous, $excluding];
                continue;
            }
            if (!$already) {
                $entry->debit($doubtful, $including, $party->reference())->credit($cell, $including, $cellParty);
            }
            $loss = LineValue::int($line, 'loss');
            $needed = InventoryRounding::percent($excluding, $loss);
            $change = $needed->minus($previous);
            $change->isNegative()
                ? $entry->debit($depreciation, $change->abs())->credit($context->account(self::REPRISE), $change->abs())
                : $entry->debit($context->account(self::DOTATION), $change)->credit($depreciation, $change);
            $rows[] = [$party->code.' '.$party->name, 'Douteuse, '.FrenchFormat::percent(BigDecimal::ofUnscaledValue($loss, 2)), $including, $excluding, $needed, $previous, $change->isPositive() ? $change : null, $change->isNegative() ? $change->abs() : null, null];
        }

        return new InventoryComputation([
            new InventoryTable('Créances douteuses et irrécouvrables au '.FrenchFormat::date($context->end), [
                ['label' => 'Client', 'numeric' => false],
                ['label' => 'Situation', 'numeric' => false],
                ['label' => 'Créance TTC', 'numeric' => true],
                ['label' => 'HT', 'numeric' => true],
                ['label' => 'Dépréciation nécessaire', 'numeric' => true],
                ['label' => 'Antérieure', 'numeric' => true],
                ['label' => 'Dotation', 'numeric' => true],
                ['label' => 'Reprise', 'numeric' => true],
                ['label' => 'Perte', 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', null, $sum($rows, 2), $sum($rows, 3), $sum($rows, 4), $sum($rows, 5), $sum($rows, 6), $sum($rows, 7), $sum($rows, 8)]),
        ], $entry->all());
    }
}
