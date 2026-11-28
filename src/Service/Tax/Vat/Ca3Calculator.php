<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

/**
 * The CA3 from the VAT reading of a period (step 3.1a). Each item goes to the lines its code names -
 * the base to the operations' line (A1, B2…), base and tax to the line of its rate (08, 9B…), the tax
 * to the « dont » line and, for a deduction, to its line (19, 20) -, summed in cents, then each line
 * rounded to the euro once (VatRounding); the credit carried from the previous return and the refund
 * asked are whole euros already. The totals are the form's (`Ca3Form::complete()`). Pure.
 */
final class Ca3Calculator
{
    public static function compute(Ca3Form $form, VatReading $reading, int $previousCredit = 0, int $refund = 0): Ca3Computation
    {
        /** @var array<string, array{base: int, tax: int}> $cents */
        $cents = [];
        $sources = [];
        $add = static function (?string $line, int $base, int $tax, VatItem $item) use (&$cents, &$sources): void {
            if (null === $line) {
                return;
            }
            $cents[$line] ??= ['base' => 0, 'tax' => 0];
            $cents[$line]['base'] += $base;
            $cents[$line]['tax'] += $tax;
            $sources[$line][] = $item;
        };
        foreach ($reading->items as $item) {
            if ($item->operation->isDeductible()) {
                $add($form->taxLine($item->operation, $item->rate), 0, $item->tax, $item);
                $add($form->ofWhichLine($item->operation), 0, $item->tax, $item);
                continue;
            }
            $add($form->baseLine($item->operation), $item->base, 0, $item);
            $add($form->taxLine($item->operation, $item->rate), $item->base, $item->tax, $item);
            $add($form->ofWhichLine($item->operation), 0, $item->tax, $item);
        }
        $detail = [];
        foreach ($cents as $line => $amounts) {
            $detail[(string) $line] = new Ca3Value(VatRounding::euros($amounts['base']), VatRounding::euros($amounts['tax']));
        }
        if (0 !== $previousCredit) {
            $detail[$form->role('previous_credit')] = new Ca3Value(null, $previousCredit);
        }
        if (0 !== $refund) {
            $detail[$form->role('refund')] = new Ca3Value(null, $refund);
        }

        /** @var array<string, list<VatItem>> $sources */
        return new Ca3Computation($form->complete($detail), $sources);
    }
}
