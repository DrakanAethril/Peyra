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

/**
 * Écarts de conversion (step 3.5, simple), pure: one line per receivable or debt in a currency still
 * open at the last day - its amount in euros as booked, its amount in the currency and the closing
 * rate (euros for one unit). Its value at the closing rate is the amount × the rate, half up to the
 * cent; the receivable or the debt is brought to it against 476 (a latent loss: a receivable worth
 * less, a debt costing more) or 477 (a latent gain), and a provision for exchange loss (1515) covers
 * every latent loss - its dotation (6865) or reprise (7865) from what 1515 opened the exercise on.
 * Reversed at the next opening, the provision excepted.
 */
final class ConversionAssistant implements InventoryAssistant
{
    public const string ASSET_DIFFERENCE = '476000';
    public const string LIABILITY_DIFFERENCE = '477000';
    public const string PROVISION = '151500';
    public const string DOTATION = '686500';
    public const string REPRISE = '786500';

    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Conversion;
    }

    public function explanation(): string
    {
        return 'Une ligne par créance ou dette en devises non réglée au dernier jour : le montant comptabilisé en euros, le montant en devises et le cours de clôture (euros pour une unité de devise). La différence va en 476 (perte latente) ou 477 (gain latent) ; la provision pour perte de change couvre les pertes latentes.';
    }

    public function fields(InventoryContext $context): array
    {
        return [
            new InventoryField('label', 'Objet', InventoryFieldType::Text, true),
            new InventoryField('side', 'Sens', InventoryFieldType::Choice, false, [['value' => 'receivable', 'label' => 'Créance'], ['value' => 'debt', 'label' => 'Dette']]),
            new InventoryField('thirdParty', 'Tiers', InventoryFieldType::ThirdParty, true),
            new InventoryField('booked', 'Comptabilisé en euros', InventoryFieldType::Amount, true),
            new InventoryField('units', 'Montant en devises', InventoryFieldType::Decimal, true),
            new InventoryField('rate', 'Cours de clôture', InventoryFieldType::Decimal, true),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $code = LineValue::text($line, 'thirdParty');
            $party = $context->party($code);
            $receivable = 'debt' !== LineValue::text($line, 'side');
            if ('' !== $code && (null === $party || null === $party->account || ($receivable ? !$party->customer : !$party->supplier))) {
                $errors[$index]['thirdParty'] = \sprintf($receivable ? '%s n’est pas un client tenu sur un compte du dossier.' : '%s n’est pas un fournisseur tenu sur un compte du dossier.', $code);
            }
            if (LineValue::int($line, 'booked') < 0) {
                $errors[$index]['booked'] = 'Le montant est positif.';
            }
        }

        return $errors;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $entry = new EntryLines();
        $rows = [];
        $losses = Money::zero();
        $gains = Money::zero();
        foreach ($lines as $line) {
            $party = $context->party(LineValue::text($line, 'thirdParty'));
            $units = LineValue::decimal($line, 'units');
            $rate = LineValue::decimal($line, 'rate');
            if (null === $party || null === $units || null === $rate) {
                continue;
            }
            [$cell, $cellParty] = $party->ownCells();
            $receivable = 'debt' !== LineValue::text($line, 'side');
            $booked = LineValue::money($line, 'booked');
            $closing = InventoryRounding::converted($units, $rate);
            $loss = $receivable ? $booked->minus($closing) : $closing->minus($booked);
            if ($loss->isPositive()) {
                $entry->debit($context->account(self::ASSET_DIFFERENCE), $loss)->credit($cell, $loss, $cellParty);
                $losses = $losses->plus($loss);
            } elseif ($loss->isNegative()) {
                $entry->debit($cell, $loss->abs(), $cellParty)->credit($context->account(self::LIABILITY_DIFFERENCE), $loss->abs());
                $gains = $gains->plus($loss->abs());
            }
            $rows[] = [LineValue::text($line, 'label'), ($receivable ? 'Créance ' : 'Dette ').$party->code, $booked, FrenchFormat::number($units).' × '.FrenchFormat::number($rate), $closing, $loss->isPositive() ? $loss : null, $loss->isNegative() ? $loss->abs() : null];
        }
        $provision = $context->account(self::PROVISION);
        $previous = $context->opening($provision)->negated();
        $change = $losses->minus($previous);
        if ($change->isNegative()) {
            $entry->debit($provision, $change->abs())->credit($context->account(self::REPRISE), $change->abs());
        } else {
            $entry->debit($context->account(self::DOTATION), $change)->credit($provision, $change);
        }
        $notes = [] === $rows && $previous->isZero() ? [] : [\sprintf('Provision pour perte de change (%s) : nécessaire %s €, au bilan d’ouverture %s €, donc %s %s €.', $provision, FrenchFormat::amount($losses), FrenchFormat::amount($previous), $change->isNegative() ? 'reprise de' : 'dotation de', FrenchFormat::amount($change->abs()))];

        return new InventoryComputation([
            new InventoryTable('Créances et dettes en devises au '.FrenchFormat::date($context->end), [
                ['label' => 'Objet', 'numeric' => false],
                ['label' => 'Tiers', 'numeric' => false],
                ['label' => 'Comptabilisé', 'numeric' => true],
                ['label' => 'Devises × cours', 'numeric' => true],
                ['label' => 'Au cours de clôture', 'numeric' => true],
                ['label' => 'Perte latente', 'numeric' => true],
                ['label' => 'Gain latent', 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', null, null, null, null, $losses, $gains]),
        ], $entry->all(), $notes);
    }

    /** Whether an account's line of a conversion entry is the provision's, kept at the reversal (15, 68, 78). */
    public static function isProvisionLine(string $account): bool
    {
        return str_starts_with($account, '15') || str_starts_with($account, '68') || str_starts_with($account, '78');
    }
}
