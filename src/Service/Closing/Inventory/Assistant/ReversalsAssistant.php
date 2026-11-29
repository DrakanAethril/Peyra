<?php

declare(strict_types=1);

namespace App\Service\Closing\Inventory\Assistant;

use App\Enum\Closing\InventoryWorkKind;
use App\Service\Closing\Inventory\InventoryComputation;
use App\Service\Closing\Inventory\InventoryContext;
use App\Service\Closing\Inventory\InventoryTable;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * Extournes (step 3.5), pure: on the exercise's first day, the entries of the previous exercise's
 * accruals, accrued interest and conversion differences (InventoryWorkKind::isReversedAtOpening(),
 * their pièces still standing) are written again debit for credit, so that the charge or the product
 * they attached to the previous exercise does not count twice when its invoice comes. The provision for
 * exchange loss (15, 68, 78) is not reversed: it is adjusted at the next inventory. No hypotheses.
 */
final class ReversalsAssistant implements InventoryAssistant
{
    public function kind(): InventoryWorkKind
    {
        return InventoryWorkKind::Reversals;
    }

    public function explanation(): string
    {
        return 'Les régularisations, les intérêts courus et les écarts de conversion de l’exercice précédent sont contrepassés au premier jour de l’exercice : chaque ligne repasse au sens contraire. La provision pour perte de change n’est pas extournée.';
    }

    public function fields(InventoryContext $context): array
    {
        return [];
    }

    public function check(InventoryContext $context, array $lines): array
    {
        return [];
    }

    public function compute(InventoryContext $context, array $lines): InventoryComputation
    {
        $mirrored = [];
        $rows = [];
        $debit = Money::zero();
        $credit = Money::zero();
        foreach ($context->previousLines as ['document' => $document, 'line' => $line]) {
            $number = ctype_digit($line->account) ? $line->account : '';
            if ('' !== $number && ConversionAssistant::isProvisionLine($number)) {
                continue;
            }
            $mirror = new GridLine($line->account, $line->thirdParty, '', $line->credit, $line->debit);
            $mirrored[] = $mirror;
            $rows[] = [$document, $line->account.('' === $line->thirdParty ? '' : ' '.$line->thirdParty), Money::cents($mirror->debit), Money::cents($mirror->credit)];
            $debit = $debit->plus(Money::cents($mirror->debit));
            $credit = $credit->plus(Money::cents($mirror->credit));
        }

        return new InventoryComputation([
            new InventoryTable('Extournes au '.FrenchFormat::date($context->start), [
                ['label' => 'Pièce d’origine', 'numeric' => false],
                ['label' => 'Compte', 'numeric' => false],
                ['label' => 'Débit', 'numeric' => true],
                ['label' => 'Crédit', 'numeric' => true],
            ], $rows, [] === $rows ? null : ['Total', null, $debit, $credit]),
        ], $mirrored);
    }
}
