<?php

declare(strict_types=1);

namespace App\Service\Sales;

use App\Enum\Sales\SalesDocumentType;
use App\Service\Accounting\Entry\GridLine;
use App\Service\Document\Processing\PieceParty;
use App\Service\Document\Processing\PieceProposal;
use App\Service\Shared\Money;
use Brick\Math\BigDecimal;

/**
 * The entry a validated invoicing document asks for (step 2.3b, pure): what AccountingGateway is
 * handed, in the grid's own shape (PieceProposal). It never reads anything but what it is given.
 *
 * - An invoice: the customer debited with the amount due (the total including tax less the
 *   deposits), each deposit taken back - 419100 debited with its bases, its VAT debited on the
 *   account it was credited to -, the cash discount on 665000, the revenue credited account by
 *   account (an article's revenue account, 706000 for a free line), the VAT of each rate credited.
 * - A deposit invoice: the customer debited with its total, 419100 credited with its bases (the
 *   advance received on the order), its VAT credited.
 * - A credit note: the invoice's entry, sides reversed.
 *
 * **Two rates of VAT never share a line** (step 9E.R1a): an account that takes sales, a discount or an advance at two rates has a line
 * for each, so that the entry says the base of each VAT line - what the preparation of the CA3 reads (VatEntryReading).
 *
 * The VAT is credited on 445710 « TVA collectée », or on 445800 « Taxes sur le chiffre d'affaires
 * à régulariser ou en attente » when it is due on receipt: the payment moves it to 445710 (step 2.6).
 */
final class SalesEntries
{
    public const string COLLECTED_VAT = '445710';
    public const string VAT_ON_RECEIPTS = '445800';
    public const string CUSTOMER_ADVANCES = '419100';
    public const string CASH_DISCOUNTS = '665000';
    /** A free line's revenue: « Prestations de services ». */
    public const string DEFAULT_REVENUE = '706000';

    /**
     * @param list<array{account: string, rate: string, amount: Money}> $revenue one per line, the account its article names and its rate of VAT
     * @param string                                                       $customerCode the customer's code, for the 419100 lines
     */
    public static function propose(
        SalesDocumentType $type,
        PieceParty $party,
        string $customerCode,
        string $number,
        \DateTimeImmutable $date,
        ?\DateTimeImmutable $dueDate,
        array $revenue,
        SalesTotals $totals,
        bool $vatOnReceipts,
        string $journal,
    ): PieceProposal {
        if (!$type->isInvoicing()) {
            throw new \LogicException('Only an invoicing document goes to the books.');
        }
        // An invoice puts the customer on the debit; a credit note reverses every side.
        $customerOnDebit = SalesDocumentType::CreditNote !== $type;
        $lines = [];
        $lines[] = self::line($party->accountCell, $party->thirdPartyCell, $totals->amountDue, $customerOnDebit, $dueDate?->format('Y-m-d'));

        if ([] !== $totals->deposits) {
            $advances = [];
            $taken = [];
            foreach ($totals->deposits as $deposit) {
                foreach ($deposit->vatLines as $vat) {
                    $advances[] = ['account' => self::CUSTOMER_ADVANCES, 'rate' => $vat->rate, 'amount' => $vat->base];
                    $taken[] = ['account' => $deposit->vatOnReceipts ? self::VAT_ON_RECEIPTS : self::COLLECTED_VAT, 'rate' => $vat->rate, 'amount' => $vat->vat];
                }
            }
            foreach (self::byAccountAndRate($advances) as $row) {
                $lines[] = self::line($row['account'], $customerCode, $row['amount'], $customerOnDebit, null);
            }
            foreach (self::byAccountAndRate($taken) as $row) {
                $lines[] = self::line($row['account'], '', $row['amount'], $customerOnDebit, null);
            }
        }
        if (!$totals->cashDiscount->isZero()) {
            foreach ($totals->vatLines as $vat) {
                // What the discount took off that rate's sales before their VAT.
                $sold = Money::sum(array_map(static fn (array $row): Money => self::rate($row['rate']) === self::rate($vat->rate) ? $row['amount'] : Money::zero(), $revenue));
                $lines[] = self::line(self::CASH_DISCOUNTS, '', $sold->minus($vat->base), $customerOnDebit, null);
            }
        }

        $deposit = SalesDocumentType::Deposit === $type;
        foreach (self::byAccountAndRate($deposit ? array_map(static fn (array $row): array => ['account' => self::CUSTOMER_ADVANCES] + $row, $revenue) : $revenue) as $row) {
            $lines[] = self::line($row['account'], $deposit ? $customerCode : '', $row['amount'], !$customerOnDebit, null);
        }
        foreach ($totals->vatLines as $vat) {
            $lines[] = self::line($vatOnReceipts ? self::VAT_ON_RECEIPTS : self::COLLECTED_VAT, '', $vat->vat, !$customerOnDebit, null);
        }

        return new PieceProposal(
            $journal,
            $date->format('Y-m-d'),
            $number,
            mb_substr(trim($party->name.' '.$number), 0, 250),
            array_values(array_filter($lines)),
        );
    }

    /**
     * The rows added up by account and rate, in the order each first came.
     *
     * @param list<array{account: string, rate: string, amount: Money}> $rows
     *
     * @return list<array{account: string, rate: string, amount: Money}>
     */
    private static function byAccountAndRate(array $rows): array
    {
        $sums = [];
        foreach ($rows as $row) {
            $key = $row['account'].' '.self::rate($row['rate']);
            $sums[$key] = ['amount' => ($sums[$key]['amount'] ?? Money::zero())->plus($row['amount'])] + $row;
        }

        return array_values($sums);
    }

    /** « 20.00 » and « 20 » are one rate. */
    private static function rate(string $rate): string
    {
        return (string) BigDecimal::of($rate)->strippedOfTrailingZeros();
    }

    /** A line on the debit or the credit; none for a zero amount. */
    private static function line(string $account, string $thirdParty, Money $amount, bool $debit, ?string $due): ?GridLine
    {
        if ($amount->isZero()) {
            return null;
        }
        if ($amount->isNegative()) {
            $debit = !$debit;
            $amount = $amount->abs();
        }

        return new GridLine($account, $thirdParty, '', $debit ? $amount->cents : 0, $debit ? 0 : $amount->cents, $due);
    }
}
