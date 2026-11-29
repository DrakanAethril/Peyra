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
 * Provisions pour risques et charges (step 3.5), pure: one line per risk or charge, its account by its
 * nature (litiges 1511, garanties 1512, amendes 1514, autres risques 1518, autres charges 158), the
 * amount it needs at the last day and what it was; the entry is the difference - dotation 6815 or
 * reprise 7815 (exploitation). The provision for an exchange loss belongs to the conversion
 * differences (1515).
 */
final class ProvisionsAssistant implements InventoryAssistant
{
    private const array NATURES = [
        '151100' => 'Litiges',
        '151200' => 'Garanties données aux clients',
        '151400' => 'Amendes et pénalités',
        '151800' => 'Autres risques',
        '158000' => 'Autres charges',
    ];

    public const string DOTATION = '681500';
    public const string REPRISE = '781500';

    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Provisions;
    }

    public function explanation(): string
    {
        return 'Une ligne par risque ou charge : sa nature, le montant nécessaire au dernier jour et la provision déjà constituée. L’écriture constate la différence : dotation si le risque grandit, reprise s’il diminue ou disparaît (montant nécessaire nul). La provision pour perte de change se calcule avec les écarts de conversion.';
    }

    public function fields(InventoryContext $context): array
    {
        $natures = [];
        foreach (self::NATURES as $account => $label) {
            $natures[] = ['value' => (string) $account, 'label' => $label];
        }

        return [
            new InventoryField('label', 'Objet', InventoryFieldType::Text, true),
            new InventoryField('nature', 'Nature', InventoryFieldType::Choice, false, $natures),
            new InventoryField('needed', 'Montant nécessaire', InventoryFieldType::Amount),
            new InventoryField('previous', 'Provision antérieure', InventoryFieldType::Amount),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            if (LineValue::int($line, 'needed') < 0 || LineValue::int($line, 'previous') < 0) {
                $errors[$index]['needed'] = 'Les montants sont positifs.';
            }
        }

        return $errors;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $entry = new EntryLines();
        $rows = [];
        $total = ['needed' => Money::zero(), 'previous' => Money::zero(), 'dotation' => Money::zero(), 'reprise' => Money::zero()];
        foreach ($lines as $line) {
            $nature = LineValue::text($line, 'nature');
            $account = $context->account(isset(self::NATURES[$nature]) ? $nature : '151800');
            $needed = LineValue::money($line, 'needed');
            $previous = LineValue::money($line, 'previous');
            $change = $needed->minus($previous);
            if ($change->isNegative()) {
                $entry->debit($account, $change->abs())->credit($context->account(self::REPRISE), $change->abs());
            } else {
                $entry->debit($context->account(self::DOTATION), $change)->credit($account, $change);
            }
            $dotation = $change->isPositive() ? $change : Money::zero();
            $reprise = $change->isNegative() ? $change->abs() : Money::zero();
            $rows[] = [LineValue::text($line, 'label'), $account, $needed, $previous, $dotation->isZero() ? null : $dotation, $reprise->isZero() ? null : $reprise];
            foreach (['needed' => $needed, 'previous' => $previous, 'dotation' => $dotation, 'reprise' => $reprise] as $key => $amount) {
                $total[$key] = $total[$key]->plus($amount);
            }
        }

        return new InventoryComputation([
            new InventoryTable('Provisions au '.FrenchFormat::date($context->end), [
                ['label' => 'Objet', 'numeric' => false],
                ['label' => 'Compte', 'numeric' => false],
                ['label' => 'Nécessaire', 'numeric' => true],
                ['label' => 'Antérieure', 'numeric' => true],
                ['label' => 'Dotation', 'numeric' => true],
                ['label' => 'Reprise', 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', null, $total['needed'], $total['previous'], $total['dotation'], $total['reprise']]),
        ], $entry->all());
    }
}
