<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Assets\Depreciation\DayCount;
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
 * Régularisations (step 3.5), pure: each line is one charge or product to attach to the exercise it
 * belongs to, by its nature:
 *
 * - **charge / produit constaté d'avance**: 486 / the charge, the product / 487 - for the part of the
 *   period « du … au … » after the exercise's last day (amount × days after ÷ days of the period, on a
 *   year of 360 days), or the amount typed when no period is given;
 * - **facture non parvenue**: the charge and its VAT (44586) / 408; **facture à établir**: 418 / the
 *   product and its VAT (44587);
 * - **avoir à recevoir**: 4098 (the supplier) / the charge reduced and its VAT (44586); **avoir à
 *   établir**: the product reduced and its VAT (44587) / 4198 (the customer);
 * - **charge à payer**: the charge / 4286 (or the account typed: 4282, 4382, 4486…).
 *
 * The counterpart is the nature's unless another is typed. All of it is reversed at the next
 * exercise's opening (the reversals).
 */
final class AccrualsAssistant implements InventoryAssistant
{
    private const array NATURES = [
        'cca' => ['Charge constatée d’avance', '486000', 'charge'],
        'pca' => ['Produit constaté d’avance', '487000', 'product'],
        'fnp' => ['Facture non parvenue', '408100', 'charge'],
        'fae' => ['Facture à établir', '418100', 'product'],
        'aar' => ['Avoir à recevoir', '409800', 'charge'],
        'aae' => ['Avoir à établir', '419800', 'product'],
        'cap' => ['Charge à payer', '428600', 'charge'],
    ];

    public const string DEDUCTIBLE_VAT = '445860';
    public const string COLLECTED_VAT = '445870';

    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Accruals;
    }

    public function explanation(): string
    {
        return 'Une ligne par charge ou produit à rattacher à son exercice. Pour une charge ou un produit constaté d’avance, donnez le montant de toute la période et ses dates : la part postérieure à la clôture est calculée sur une année de 360 jours ; sans dates, le montant est celui de la régularisation. La contrepartie est celle de la nature (486, 487, 408, 418, 4098, 4198, 4286) sauf si vous en tapez une autre. Un avoir à recevoir ou à établir nomme son fournisseur ou son client.';
    }

    public function fields(InventoryContext $context): array
    {
        $natures = [];
        foreach (self::NATURES as $value => [$label]) {
            $natures[] = ['value' => $value, 'label' => $label];
        }

        return [
            new InventoryField('nature', 'Nature', InventoryFieldType::Choice, false, $natures),
            new InventoryField('label', 'Objet', InventoryFieldType::Text, true),
            new InventoryField('account', 'Compte de charge ou de produit', InventoryFieldType::Account, true),
            new InventoryField('amount', 'Montant HT', InventoryFieldType::Amount, true),
            new InventoryField('vat', 'TVA', InventoryFieldType::Amount),
            new InventoryField('from', 'Période du', InventoryFieldType::Date),
            new InventoryField('to', 'au', InventoryFieldType::Date),
            new InventoryField('counterpart', 'Contrepartie', InventoryFieldType::Account),
            new InventoryField('thirdParty', 'Tiers', InventoryFieldType::ThirdParty),
        ];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        $errors = [];
        foreach ($lines as $index => $line) {
            $nature = self::nature($line);
            [, , $side] = self::NATURES[$nature];
            $account = LineValue::text($line, 'account');
            if ('' !== $account && !str_starts_with($account, 'charge' === $side ? '6' : '7')) {
                $errors[$index]['account'] = 'charge' === $side ? 'Un compte de charge (classe 6) est attendu.' : 'Un compte de produit (classe 7) est attendu.';
            }
            if (LineValue::int($line, 'amount') < 0 || LineValue::int($line, 'vat') < 0) {
                $errors[$index]['amount'] = 'Les montants sont positifs : la nature dit le sens.';
            }
            if (0 !== LineValue::int($line, 'vat') && \in_array($nature, ['cca', 'pca', 'cap'], true)) {
                $errors[$index]['vat'] = 'Pas de TVA sur cette régularisation : seules les factures et les avoirs en portent.';
            }
            $from = LineValue::date($line, 'from');
            $to = LineValue::date($line, 'to');
            if ((null === $from) !== (null === $to)) {
                $errors[$index]['to'] = 'Donnez les deux dates de la période, ou aucune.';
            } elseif (null !== $from && null !== $to) {
                if (!\in_array($nature, ['cca', 'pca'], true)) {
                    $errors[$index]['from'] = 'La période sert aux charges et produits constatés d’avance.';
                } elseif ($from > $context->end || $to <= $context->end || $to < $from) {
                    $errors[$index]['from'] = \sprintf('La période commence au plus tard le %s et finit après.', FrenchFormat::date($context->end));
                }
            }
            $party = LineValue::text($line, 'thirdParty');
            if ('' !== $party && null === $context->party($party)) {
                $errors[$index]['thirdParty'] = \sprintf('Le tiers %s n’existe pas dans le dossier.', $party);
            } elseif ('' === $party && \in_array($nature, ['aar', 'aae'], true)) {
                $errors[$index]['thirdParty'] = 'Un avoir nomme son fournisseur ou son client (compte collectif 4098 ou 4198).';
            }
        }

        return $errors;
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $entry = new EntryLines();
        $rows = [];
        $total = Money::zero();
        $vatTotal = Money::zero();
        foreach ($lines as $line) {
            $nature = self::nature($line);
            [$label, $default] = self::NATURES[$nature];
            $account = LineValue::text($line, 'account');
            $typed = LineValue::text($line, 'counterpart');
            $counterpart = '' !== $typed ? $typed : $context->account($default);
            $party = $context->party(LineValue::text($line, 'thirdParty'));
            $reference = null === $party ? '' : $party->reference();
            [$amount, $calculation] = self::amount($context, $line);
            $vat = \in_array($nature, ['cca', 'pca', 'cap'], true) ? Money::zero() : LineValue::money($line, 'vat');
            $including = $amount->plus($vat);
            match ($nature) {
                'cca' => $entry->debit($counterpart, $amount)->credit($account, $amount),
                'pca' => $entry->debit($account, $amount)->credit($counterpart, $amount),
                'fnp' => $entry->debit($account, $amount)->debit($context->account(self::DEDUCTIBLE_VAT), $vat)->credit($counterpart, $including, $reference),
                'fae' => $entry->debit($counterpart, $including, $reference)->credit($account, $amount)->credit($context->account(self::COLLECTED_VAT), $vat),
                'aar' => $entry->debit($counterpart, $including, $reference)->credit($account, $amount)->credit($context->account(self::DEDUCTIBLE_VAT), $vat),
                'aae' => $entry->debit($account, $amount)->debit($context->account(self::COLLECTED_VAT), $vat)->credit($counterpart, $including, $reference),
                default => $entry->debit($account, $amount)->credit($counterpart, $amount),
            };
            $rows[] = [$label, LineValue::text($line, 'label'), $account, $calculation, $amount, $vat->isZero() ? null : $vat, $counterpart.('' === $reference ? '' : ' '.$reference)];
            $total = $total->plus($amount);
            $vatTotal = $vatTotal->plus($vat);
        }

        return new InventoryComputation([
            new InventoryTable('Régularisations au '.FrenchFormat::date($context->end), [
                ['label' => 'Nature', 'numeric' => false],
                ['label' => 'Objet', 'numeric' => false],
                ['label' => 'Compte', 'numeric' => false],
                ['label' => 'Calcul', 'numeric' => false],
                ['label' => 'Montant HT', 'numeric' => true],
                ['label' => 'TVA', 'numeric' => true],
                ['label' => 'Contrepartie', 'numeric' => false],
            ], $rows, [] === $rows ? null : ['Total', null, null, null, $total, $vatTotal, null]),
        ], $entry->all());
    }

    /**
     * The amount of the regularisation and how it was found: the part of the period after the
     * exercise's last day for a prepaid charge or an unearned product with dates, else the amount typed.
     *
     * @param array<string, string|int|bool> $line
     *
     * @return array{0: Money, 1: string}
     */
    public static function amount(InventoryContext $context, array $line): array
    {
        $amount = LineValue::money($line, 'amount');
        $from = LineValue::date($line, 'from');
        $to = LineValue::date($line, 'to');
        if (null === $from || null === $to || !\in_array(self::nature($line), ['cca', 'pca'], true)) {
            return [$amount, ''];
        }
        $after = DayCount::days($context->end->modify('+1 day'), $to);
        $whole = DayCount::days($from, $to);

        return [InventoryRounding::share($amount, $after, $whole), \sprintf('%s × %d / %d j', FrenchFormat::amount($amount), $after, $whole)];
    }

    /** @param array<string, string|int|bool> $line */
    private static function nature(array $line): string
    {
        $nature = LineValue::text($line, 'nature');

        return isset(self::NATURES[$nature]) ? $nature : 'cca';
    }
}
