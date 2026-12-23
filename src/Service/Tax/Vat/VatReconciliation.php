<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The cadrage of a VAT return with the books (step 3.1b; maquette 3, « Cadrage avec la comptabilité »):
 * the turnover due (accounts 70, bridged to the receipts: VatTurnover) against the bases of the sales lines, the gross VAT (4457, and 4452 when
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
        // The turnover due: accounts 70 bridged to what falls due in the period (receipts, advances, cut-off entries).
        $due = VatTurnover::of($books, $reading);
        $turnover = self::check(
            $due->label,
            $salesLines,
            $due->due,
            $due->read,
            array_sum(array_map(static fn (string $line): int => $computed->value($line)->base ?? 0, $salesLines)),
            array_sum(array_map(static fn (string $line): int => ($declared[$line] ?? new Ca3Value())->base ?? 0, $salesLines)),
            $due->documents,
            $due->where,
            $due->steps,
        );

        $reverse = self::movement($books, static fn (string $a): bool => str_starts_with($a, '4452'), false);
        $gross = $form->role('gross_vat');
        $due = static fn (string $a): bool => str_starts_with($a, '4457') || str_starts_with($a, '4452');
        $isDue = static fn (VatItem $item): bool => !$item->operation->isDeductible();
        $collected = self::check(
            0 === $reverse ? 'TVA collectée (4457)' : 'TVA brute due (4457 et 4452)',
            [$gross],
            self::movement($books, $due, false),
            self::tax($reading->items, $isDue),
            $computed->value($gross)->tax ?? 0,
            ($declared[$gross] ?? new Ca3Value())->tax ?? 0,
            self::untaken($books, $reading->items, $due, $isDue, false),
            0 === $reverse ? 'le compte 445710' : 'les comptes 445710 et 445200',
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
            $isOf = static fn (VatItem $item): bool => \in_array($item->operation, $operations, true);
            $checks[] = self::check(
                $label,
                [$line],
                self::movement($books, $accounts, true),
                self::tax($reading->items, $isOf),
                $computed->value($line)->tax ?? 0,
                ($declared[$line] ?? new Ca3Value())->tax ?? 0,
                self::untaken($books, $reading->items, $accounts, $isOf, true),
                VatOperation::DeductibleAssets === $operation ? 'le compte 445620' : 'les comptes 4456, sauf 445620 et 445670',
            );
        }

        return $checks;
    }

    /** @param list<VatCheck> $checks */
    public static function gaps(array $checks): int
    {
        return \count(array_filter($checks, static fn (VatCheck $check): bool => !$check->isOk()));
    }

    /**
     * @param list<string>                            $lines
     * @param list<string>                            $documents
     * @param list<array{label: string, amount: int}> $steps
     */
    private static function check(string $label, array $lines, int $accounting, int $read, int $computed, int $declared, array $documents, string $where, array $steps = []): VatCheck
    {
        return new VatCheck($label, $lines, $accounting, $declared, $accounting - $read, $read - 100 * $computed, 100 * ($computed - $declared), $documents, $where, $steps);
    }

    /**
     * @param list<VatItem>           $items
     * @param callable(VatItem): bool $of
     */
    private static function tax(array $items, callable $of): int
    {
        return array_sum(array_map(static fn (VatItem $item): int => $of($item) ? $item->tax : 0, $items));
    }

    /**
     * The entries whose VAT on these accounts the preparation does not take up, or not whole.
     *
     * @param list<VatEntryFact>      $books
     * @param list<VatItem>           $items
     * @param callable(string): bool  $accepts
     * @param callable(VatItem): bool $of
     *
     * @return list<string>
     */
    private static function untaken(array $books, array $items, callable $accepts, callable $of, bool $debitSide): array
    {
        $byEntry = [];
        foreach ($items as $item) {
            $byEntry[$item->entryId][] = $item;
        }
        $documents = [];
        foreach ($books as $entry) {
            if (self::movement([$entry], $accepts, $debitSide) !== self::tax($byEntry[$entry->entryId] ?? [], $of)) {
                $documents[] = $entry->document;
            }
        }

        return array_values(array_unique($documents));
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
