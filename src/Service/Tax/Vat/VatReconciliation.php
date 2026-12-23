<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The cadrage of a VAT return with the books (step 3.1b; maquette 3, « Cadrage avec la comptabilité »):
 * the turnover (accounts 70) against the bases of the sales lines, the gross VAT (4457, and 4452 when
 * VAT is autoliquidated) against the total of line 16, the deductible VAT on fixed assets (44562) and
 * on the rest (other 4456) against their lines. The lines are the millésime's (codes and roles of the
 * form), never written here. Entries in the brouillard and liquidation entries are not books of the
 * period. Each gap is split into what explains it (VatCheck). Pure.
 */
final class VatReconciliation
{
    private const array SALES = [VatOperation::DomesticSale, VatOperation::IntraSupply, VatOperation::Export, VatOperation::ForeignServiceSupply];

    /**
     * @param array<string, Ca3Value> $declared the return as kept or typed, line => whole euros
     * @param list<VatEntryFact>      $entries  the period's entries, as the reading got them
     *
     * @return list<VatCheck>
     */
    public static function reconcile(Ca3Form $form, array $declared, Ca3Computation $computed, VatReading $reading, array $entries): array
    {
        $books = array_values(array_filter($entries, static fn (VatEntryFact $entry): bool => $entry->validated && !VatEntryReading::isLiquidation($entry)));

        $salesLines = array_values(array_unique(array_filter(array_map(static fn (VatOperation $operation): ?string => $form->baseLine($operation), self::SALES))));
        $sales = array_filter($reading->items, static fn (VatItem $item): bool => \in_array($item->operation, self::SALES, true));
        // What else the return's sales lines hold (review 3.9): a cash discount granted or a bad debt written off with
        // its VAT (665, 654 beside 4457) lowers the taxable turnover, a fixed asset sold with VAT (757, 775) adds to it.
        $taxed = array_values(array_filter($books, static fn (VatEntryFact $entry): bool => [] !== array_filter($entry->lines, static fn ($line): bool => str_starts_with($line->account, '4457'))));
        $discounts = self::movement($taxed, static fn (string $a): bool => str_starts_with($a, '665') || str_starts_with($a, '654'), true);
        $others = self::movement($taxed, static fn (string $a): bool => str_starts_with($a, '7') && !str_starts_with($a, '70'), false);
        $turnover = self::check(
            'Chiffre d’affaires (comptes 70'.(0 !== $others ? ', autres produits taxés' : '').(0 !== $discounts ? ', escomptes et créances irrécouvrables 665, 654' : '').')',
            $salesLines,
            self::movement($books, static fn (string $a): bool => str_starts_with($a, '70'), false) + $others - $discounts,
            array_sum(array_map(static fn (VatItem $item): int => $item->base, $sales)),
            array_sum(array_map(static fn (string $line): int => $computed->value($line)->base ?? 0, $salesLines)),
            array_sum(array_map(static fn (string $line): int => ($declared[$line] ?? new Ca3Value())->base ?? 0, $salesLines)),
        );

        $reverse = self::movement($books, static fn (string $a): bool => str_starts_with($a, '4452'), false);
        $gross = $form->role('gross_vat');
        $collected = self::check(
            0 === $reverse ? 'TVA collectée (4457)' : 'TVA brute due (4457 et 4452)',
            [$gross],
            self::movement($books, static fn (string $a): bool => str_starts_with($a, '4457'), false) + $reverse,
            array_sum(array_map(static fn (VatItem $item): int => $item->operation->isDeductible() ? 0 : $item->tax, $reading->items)),
            $computed->value($gross)->tax ?? 0,
            ($declared[$gross] ?? new Ca3Value())->tax ?? 0,
        );

        $checks = [$turnover, $collected];
        foreach ([
            [VatOperation::DeductibleOther, 'TVA déductible sur ABS (4456)', static fn (string $a): bool => str_starts_with($a, '4456') && !str_starts_with($a, '44562') && !str_starts_with($a, '44567'), [VatOperation::DeductibleOther, VatOperation::DeductibleImport]],
            [VatOperation::DeductibleAssets, 'TVA déductible sur immobilisations (44562)', static fn (string $a): bool => str_starts_with($a, '44562'), [VatOperation::DeductibleAssets]],
        ] as [$operation, $label, $accounts, $operations]) {
            $line = $form->taxLine($operation, null);
            if (null === $line) {
                continue;
            }
            $checks[] = self::check(
                $label,
                [$line],
                self::movement($books, $accounts, true),
                array_sum(array_map(static fn (VatItem $item): int => \in_array($item->operation, $operations, true) ? $item->tax : 0, $reading->items)),
                $computed->value($line)->tax ?? 0,
                ($declared[$line] ?? new Ca3Value())->tax ?? 0,
            );
        }

        return $checks;
    }

    /** @param list<VatCheck> $checks */
    public static function gaps(array $checks): int
    {
        return \count(array_filter($checks, static fn (VatCheck $check): bool => !$check->isOk()));
    }

    /** @param list<string> $lines */
    private static function check(string $label, array $lines, int $accounting, int $read, int $computed, int $declared): VatCheck
    {
        return new VatCheck($label, $lines, $accounting, $declared, $accounting - $read, $read - 100 * $computed, 100 * ($computed - $declared));
    }

    /**
     * The movement of the period on some accounts, in cents: debit less credit, or credit less debit.
     *
     * @param list<VatEntryFact>     $entries
     * @param callable(string): bool $accepts
     */
    private static function movement(array $entries, callable $accepts, bool $debitSide): int
    {
        $sum = 0;
        foreach ($entries as $entry) {
            foreach ($entry->lines as $line) {
                if ($accepts($line->account)) {
                    $sum += $debitSide ? $line->debit - $line->credit : $line->credit - $line->debit;
                }
            }
        }

        return $sum;
    }
}
