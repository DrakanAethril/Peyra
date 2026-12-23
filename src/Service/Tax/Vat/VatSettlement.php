<?php

declare(strict_types=1);

namespace App\Service\Tax\Vat;

use App\Service\Accounting\Entry\GridLine;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Shared\FrenchFormat;
use App\Service\Shared\Money;

/**
 * The liquidation entry of a VAT return (step 3.1b; maquette 3, « Écriture de liquidation »), from the
 * return and the VAT the preparation read, pure:
 *
 * - the collected and autoliquidated VAT of the period at the debit of the accounts it was entered on
 *   (445710, 445200…), the deductible VAT at the credit of its accounts (445620, 445660…), in cents;
 * - the credit carried from the previous return (line 22) at the credit of 445670;
 * - the net VAT due (line 28), in whole euros, at the credit of 445510; or the credit to carry (line
 *   27) at the debit of 445670 and the refund asked (line 26) at the debit of 445830;
 * - what the rounding to the euro leaves at 658000 (a charge) or 758000 (a product).
 *
 * A gap beyond the rounding - half a euro per line of the return - means the return does not come from
 * the books: no entry is proposed, the fault says why.
 */
final class VatSettlement
{
    public const string DUE = '445510';
    public const string CREDIT = '445670';
    public const string REFUND = '445830';
    public const string ROUNDING_CHARGE = '658000';
    public const string ROUNDING_PRODUCT = '758000';

    /** @param array<string, Ca3Value> $declared the return, line => whole euros, totals included */
    public static function propose(Ca3Form $form, array $declared, VatReading $reading, string $journal, \DateTimeImmutable $day, string $document, string $label): VatSettlementProposal
    {
        /** @var array<array-key, int> $debits account => cents (a numeric account is an int key) */
        $debits = [];
        /** @var array<array-key, int> $credits */
        $credits = [];
        foreach ($reading->items as $item) {
            $account = $item->taxAccounts[0] ?? null;
            if (null === $account || 0 === $item->tax) {
                continue;
            }
            if ($item->operation->isDeductible()) {
                $credits[$account] = ($credits[$account] ?? 0) + $item->tax;
            } else {
                $debits[$account] = ($debits[$account] ?? 0) + $item->tax;
            }
        }
        $euros = static fn (string $role): int => 100 * (($declared[$form->role($role)] ?? new Ca3Value())->tax ?? 0);
        $credits[self::CREDIT] = ($credits[self::CREDIT] ?? 0) + $euros('previous_credit');
        $debits[self::CREDIT] = ($debits[self::CREDIT] ?? 0) + $euros('credit_to_carry');
        $debits[self::REFUND] = ($debits[self::REFUND] ?? 0) + $euros('refund');
        $credits[self::DUE] = ($credits[self::DUE] ?? 0) + $euros('net_vat_due');

        $rounding = array_sum($debits) - array_sum($credits);
        if ($rounding > 0) {
            $credits[self::ROUNDING_PRODUCT] = $rounding;
        } elseif ($rounding < 0) {
            $debits[self::ROUNDING_CHARGE] = -$rounding;
        }

        $taxLines = 0;
        foreach ($declared as $line => $value) {
            $row = $form->line((string) $line);
            if (null !== $row && $row->isEntered() && $row->hasTax() && !$value->isEmpty()) {
                ++$taxLines;
            }
        }
        if (abs($rounding) > 50 * max(1, $taxLines)) {
            return new VatSettlementProposal(null, $rounding, \sprintf('La déclaration s’écarte des écritures de la période de %s € : l’écart dépasse l’arrondi à l’euro. Cadrez la déclaration avant de la liquider.', FrenchFormat::amount(Money::cents(abs($rounding)))), 'La déclaration s’écarte des écritures de la période au-delà de l’arrondi à l’euro. Cadrez la déclaration avant de la liquider.');
        }

        $net = [];
        foreach (array_unique([...array_keys($debits), ...array_keys($credits)]) as $account) {
            $net[(string) $account] = ($debits[$account] ?? 0) - ($credits[$account] ?? 0);
        }
        $order = static fn (string $account): string => (\in_array($account, [self::CREDIT, self::REFUND, self::DUE, self::ROUNDING_CHARGE, self::ROUNDING_PRODUCT], true) ? '1' : '0').$account;
        uksort($net, static fn (int|string $a, int|string $b): int => strcmp($order((string) $a), $order((string) $b)));
        $lines = [];
        foreach ([true, false] as $debitSide) {
            foreach ($net as $account => $amount) {
                if ($debitSide && $amount > 0) {
                    $lines[] = new GridLine((string) $account, '', $label, $amount, 0);
                } elseif (!$debitSide && $amount < 0) {
                    $lines[] = new GridLine((string) $account, '', $label, 0, -$amount);
                }
            }
        }
        if ([] === $lines) {
            $nothing = 'Rien à liquider : la déclaration ne porte aucune TVA.';

            return new VatSettlementProposal(null, 0, $nothing, $nothing);
        }

        return new VatSettlementProposal(new PieceProposal($journal, $day->format('Y-m-d'), $document, $label, $lines), $rounding, null);
    }

    /**
     * The payment of the VAT due (step 3.1b): 445510 at the debit, the bank at the credit, for the net
     * due of the return in whole euros; none when nothing is due.
     *
     * @param array<string, Ca3Value> $declared
     */
    public static function payment(Ca3Form $form, array $declared, string $journal, string $bankAccount, \DateTimeImmutable $day, string $document, string $label): ?PieceProposal
    {
        $due = 100 * (($declared[$form->role('net_vat_due')] ?? new Ca3Value())->tax ?? 0);
        if ($due <= 0) {
            return null;
        }

        return new PieceProposal($journal, $day->format('Y-m-d'), $document, $label, [
            new GridLine(self::DUE, '', $label, $due, 0),
            new GridLine($bankAccount, '', $label, 0, $due),
        ]);
    }
}
